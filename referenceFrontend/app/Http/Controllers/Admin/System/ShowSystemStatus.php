<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\System;

use App\ApiClient\ApiPool;
use App\ApiClient\Migration;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /admin/system`: the System status page (ADM-17, OPS-12, SEC-59), where the database's migrations
 * stand and how the server's background work is doing. Nothing on it changes the database.
 *
 * It asks, on opening and no more: readSystemStatus, for the Database card and the Server card;
 * listMigrations with the bar's filters, for the Migrations card; readSearchState only for a person who
 * may see the search engine, and readBackupStatus only for one who may see the backups, for those two
 * lines of the Server card. A refusal of either of the first two is drawn in place of what it would have
 * drawn, on a page answered with the status that refusal has on every screen; a refusal of either of the
 * last two is said on its line. An address the list's reader had to mend is answered with a redirect to
 * the address as mended before anything is read. The cards are parts of the page, and Try again on a
 * migration whose deferred steps failed redraws RETRY_TARGET. The cards show the status as read when the
 * page was loaded, and the browser's reload reads it again. What Try again left is said as the notice; a
 * refusal of it is drawn beside the migration's Try again where the list shows that row, and as the
 * notice otherwise. Each Try again carries an idempotency key of its own and the moment the page was
 * drawn, at which the steps are scheduled; after an answer whose outcome is not known, the migration's
 * Try again carries again the key and the moment it sent, so a press again is the same call (API-4).
 */
final readonly class ShowSystemStatus
{
    /** The part of the Database card. */
    public const string DATABASE = 'systemDatabase';

    /** The part of the Server card. */
    public const string SERVER = 'systemServer';

    /** The parts Try again redraws: every part that shows what the status and the list answer. */
    public const string RETRY_TARGET = self::DATABASE.' listResults '.self::SERVER;

    /** The field of Try again's form that names the migration, kept for the page a refusal comes back to. */
    public const string MIGRATION = 'migration';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  MigrationList  $migrations  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  AdminFeedback  $feedback  What the page before left.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what the page shows.
     * @param  Factory  $views  Blade.
     * @param  CurrentPerson  $access  Which lines the person may read.
     * @param  IdempotencyKeys  $keys  The key each Try again carries.
     * @param  ClockInterface  $clock  Now, the moment the page is drawn.
     */
    public function __construct(
        private ApiPool $pool,
        private MigrationList $migrations,
        private ListRegistry $lists,
        private ListBars $bars,
        private AdminFeedback $feedback,
        private RefusalsForPeople $refusals,
        private Factory $views,
        private CurrentPerson $access,
        private IdempotencyKeys $keys,
        private ClockInterface $clock,
    ) {}

    /** The page, with the list's filters and its cursor read from the request's query. */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $this->access->token();
        $list = $this->lists->named(MigrationList::ROUTE, MigrationList::OPERATION);
        $query = $this->bars->shownOnly($list, ListReader::read($list, $request->query->all()));
        $asked = FormInput::query($request, ListDeclaration::VIEW);
        $view = $asked !== null && $this->bars->namesView($list, $asked) ? $asked : null;
        $mended = $this->bars->mended($list, $request->query->all(), $query, $view);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }
        // The status and what the bar reads, together with the organization; once the address stands, the
        // list of migrations and the states of search and backups, together.
        $this->bars->ask($list, $query);
        $status = $this->pool->readSystemStatus()->answer();
        $bar = $this->bars->bar($list, $query, $view);
        if ($bar->openView !== $view) {
            return new RedirectResponse($this->bars->url($list, $query, null), 303);
        }
        $askedSearch = $this->access->mayCall('readSearchState') ? $this->pool->readSearchState() : null;
        $askedBackups = $this->access->mayCall('readBackupStatus') ? $this->pool->readBackupStatus() : null;
        $migrations = $this->migrations->page($query);
        $statusRefused = $status instanceof Refusal ? $this->refusals->forPerson($status, 'readSystemStatus') : null;
        $listRefused = $migrations instanceof Refusal ? $this->refusals->forPerson($migrations, MigrationList::OPERATION) : null;
        $search = $askedSearch?->answer();
        $backups = $askedBackups?->answer();
        $rows = $migrations instanceof Refusal ? [] : $migrations->items;
        $refusal = $this->feedback->refusal();
        $refusedFor = $request->old(self::MIGRATION);
        $besideRow = $refusal !== null && is_string($refusedFor) && in_array($refusedFor, array_map(static fn (Migration $row): string => $row->name, $rows), true) ? $refusedFor : null;
        $refused = $statusRefused ?? $listRefused;
        $now = $this->clock->now()->format(\DateTimeInterface::ATOM);
        $keptKey = $besideRow === null ? null : $this->keys->forForm($request, null);
        $keptAt = $request->old(RetryMigrationSteps::DRAWN_AT);
        $retries = [];
        foreach ($rows as $row) {
            $kept = $row->name === $besideRow && $keptKey === $request->old(IdempotencyKeys::FIELD) && is_string($keptAt) && $keptAt !== '';
            $retries[$row->name] = $kept ? ['key' => (string) $keptKey, 'drawnAt' => (string) $keptAt] : ['key' => $this->keys->fresh(), 'drawnAt' => $now];
        }

        return new Response($this->views->make('admin.system.index', [
            'status' => $status instanceof Refusal ? null : $status,
            'statusRefusal' => $statusRefused,
            'search' => $search instanceof Refusal ? null : $search,
            'searchRefusal' => $search instanceof Refusal ? $this->refusals->forPerson($search, 'readSearchState') : null,
            'backups' => $backups instanceof Refusal ? null : $backups,
            'backupsRefusal' => $backups instanceof Refusal ? $this->refusals->forPerson($backups, 'readBackupStatus') : null,
            'migrations' => $migrations instanceof Refusal ? null : $migrations,
            'listRefusal' => $listRefused,
            'bar' => $bar,
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'kept' => $query->withoutPage(),
            'view' => $view,
            'done' => $this->feedback->notice(),
            'refusal' => $besideRow === null ? $refusal : null,
            'rowRefusal' => $besideRow === null ? null : $refusal,
            'refusedFor' => $besideRow,
            'retries' => $retries,
        ])->render(), $refused === null ? 200 : AdminResponses::statusOf($refused));
    }
}
