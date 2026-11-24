<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\System;

use App\ApiClient\ApiClient;
use App\ApiClient\Migration;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/system`: the System status page (docs/design.md ADM-17, OPS-12, SEC-59): where the
 * database's migrations stand, and how the server's background work is doing. Nothing on it changes the
 * database.
 *
 * It asks, on opening and no more: readSystemStatus, for the Database card and the Server card;
 * listMigrations with the bar's filters, for the Migrations card ({@see MigrationList}); readSearchState
 * only for a person who may see the search engine, and readBackupStatus only for one who may see the
 * backups, for those two lines of the Server card. A refusal of either of the first two is drawn in
 * place of what it would have drawn, on a page answered with the status that refusal has on every
 * screen ({@see AdminAnswers::statusOf()}); a refusal of either of the last two is said on its line.
 * An address the list's reader had to mend is answered with a redirect to the address as mended before
 * anything is read.
 *
 * The cards are parts of the page (public/assets/parts.js). Try again on a migration whose deferred
 * steps failed ({@see RetryMigrationSteps}) redraws {@see RETRY_TARGET}. One part reads itself again:
 * while a migration's deferred steps run or wait, the Database card every {@see DATABASE_SECONDS}
 * seconds, redrawing the results and the Server card from the same answer; otherwise the Server card
 * alone, every {@see SERVER_SECONDS} seconds. What Try again left is said as the notice; a refusal of it
 * is drawn beside the migration's Try again where the list shows that row, and as the notice otherwise.
 */
final readonly class ShowSystemStatus
{
    /** The part of the Database card. */
    public const string DATABASE = 'systemDatabase';

    /** The part of the Server card. */
    public const string SERVER = 'systemServer';

    /** The parts Try again redraws: every part that shows what the status and the list answer. */
    public const string RETRY_TARGET = self::DATABASE.' listResults '.self::SERVER;

    /** The parts the Database card redraws with itself when it reads itself again. */
    public const string DATABASE_READS_WITH = 'listResults '.self::SERVER;

    /** How often the Database card reads itself again while deferred steps run or wait, in seconds. */
    public const int DATABASE_SECONDS = 10;

    /** How often the Server card reads itself again otherwise, in seconds. */
    public const int SERVER_SECONDS = 30;

    /** The field of Try again's form that names the migration, kept for the page a refusal comes back to. */
    public const string MIGRATION = 'migration';

    /**
     * @param  ApiClient  $api  The API.
     * @param  MigrationList  $migrations  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  AdminFeedback  $feedback  What the page before left.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what the page shows.
     * @param  Factory  $views  Blade.
     * @param  CurrentPerson  $access  Which lines the person may see and whether they may press Try again.
     */
    public function __construct(
        private ApiClient $api,
        private MigrationList $migrations,
        private ListRegistry $lists,
        private ListBars $bars,
        private AdminFeedback $feedback,
        private RefusalsForPeople $refusals,
        private Factory $views,
        private CurrentPerson $access,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the list's filters and its cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $list = $this->lists->named(MigrationList::ROUTE);
        $query = $this->bars->shownOnly($list, ListReader::read($list, $request->query->all()));
        $asked = FormInput::query($request, ListDeclaration::VIEW);
        $view = $asked !== null && $this->bars->namesView($list, $asked) ? $asked : null;
        $mended = $this->bars->mended($list, $request->query->all(), $query, $view);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }
        $bar = $this->bars->bar($list, $query, $view);
        if ($bar->openView !== $view) {
            return new RedirectResponse($this->bars->address($list, $query, null), 303);
        }
        $status = $this->api->readSystemStatus();
        $statusRefused = $status instanceof Refusal ? $this->refusals->forPerson($status, 'readSystemStatus') : null;
        $migrations = $this->migrations->page($query);
        $listRefused = $migrations instanceof Refusal ? $this->refusals->forPerson($migrations, MigrationList::OPERATION) : null;
        $search = $this->access->holds(PermissionKey::SystemSearchStateView) ? $this->api->readSearchState() : null;
        $backups = $this->access->holds(PermissionKey::SystemBackupView) ? $this->api->readBackupStatus() : null;
        $rows = $migrations instanceof Refusal ? [] : $migrations->items;
        $refusal = $this->feedback->refusal();
        $refusedFor = $request->old(self::MIGRATION);
        $besideRow = $refusal !== null && is_string($refusedFor) && in_array($refusedFor, array_map(static fn (Migration $row): string => $row->name, $rows), true) ? $refusedFor : null;
        $refused = $statusRefused ?? $listRefused;

        return new Response($this->views->make('admin.system.index', [
            'status' => $status instanceof Refusal ? null : $status,
            'statusRefusal' => $statusRefused,
            'maySearch' => $this->access->holds(PermissionKey::SystemSearchStateView),
            'search' => $search instanceof Refusal ? null : $search,
            'searchRefusal' => $search instanceof Refusal ? $this->refusals->forPerson($search, 'readSearchState') : null,
            'mayBackups' => $this->access->holds(PermissionKey::SystemBackupView),
            'backups' => $backups instanceof Refusal ? null : $backups,
            'backupsRefusal' => $backups instanceof Refusal ? $this->refusals->forPerson($backups, 'readBackupStatus') : null,
            'migrations' => $migrations instanceof Refusal ? null : $migrations,
            'listRefusal' => $listRefused,
            'bar' => $bar,
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'kept' => $query->withoutPage(),
            'view' => $view,
            'mayRetry' => $this->access->holds(PermissionKey::SystemJobSchedule),
            'done' => $this->feedback->notice(),
            'refusal' => $besideRow === null ? $refusal : null,
            'rowRefusal' => $besideRow === null ? null : $refusal,
            'refusedFor' => $besideRow,
        ])->render(), $refused === null ? 200 : AdminAnswers::statusOf($refused));
    }
}
