<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Recovery;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Money\OrganizationDays;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\BillingWords;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/recoveryCases`: the payments board (docs/design.md PAY-35, ADM-12, PAY-26, ADM-1,
 * listRecoveryCases): everyone who is behind on anything, membership or service, the oldest first, a page
 * of the API's list at a time. It is drawn from what the list declares ({@see RecoveryCaseList}): its
 * address is read by the list's reader, and the API is asked with that, paged by its cursor. The bare
 * address lists every case, and each way in to the board opens the Open view. Over the cases stands the
 * list's bar ({@see ListBars}): Views, with the built-in views Open and one for each status; then the
 * bar's one form, with Status, Type, First due, Contact logged and On hold, each left out for a person not
 * shown its field, sent by its one Apply; then Clear all. An address the reader had to mend is answered
 * with a redirect to the address as mended before anything is read for the bar. A refusal is shown above
 * the rows in the API's words, on a page answered with the status that refusal has on every screen
 * ({@see AdminResponses::statusOf()}). Each row names the payer, leading to their page, what is affected,
 * leading to the case, what is owed, the days overdue from the day it was due, where the case stands, the
 * last message, when its link was last opened, the last contact and the next step. An open row offers Log
 * a contact ({@see ShowLogContact}) and, where it is not held, Send a reminder
 * ({@see SendRecoveryCaseReminder}), each drawn disabled for a person who may not work cases. What is
 * affected leads to the case for a person who may view cases, with the board's address, so the case's page
 * steps through the board; it is plain words for anyone else. It makes one call.
 */
final readonly class ListRecoveryCases
{
    /**
     * @param  RecoveryCaseList  $cases  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  OrganizationDays  $days  Today.
     * @param  IdempotencyKeys  $keys  The key each reminder carries.
     * @param  RefusalsForPeople  $refusals  A refused list, as the page shows it.
     * @param  UrlGenerator  $urls  Each case's address.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private RecoveryCaseList $cases,
        private ListRegistry $lists,
        private ListBars $bars,
        private CurrentPerson $access,
        private OrganizationDays $days,
        private IdempotencyKeys $keys,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The form of a case's reminder on the board, as its refusal names it.
     *
     * @param  string  $recoveryCaseId  The case's id.
     */
    public static function reminderForm(string $recoveryCaseId): string
    {
        return 'reminder'.$recoveryCaseId;
    }

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filters and the page's cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $list = $this->lists->named(RecoveryCaseList::ROUTE, RecoveryCaseList::OPERATION);
        $query = $this->bars->shownOnly($list, ListReader::read($list, $request->query->all()));
        $asked = FormInput::query($request, ListDeclaration::VIEW);
        $view = $asked !== null && $this->bars->namesView($list, $asked) ? $asked : null;
        $mended = $this->bars->mended($list, $request->query->all(), $query, $view);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }
        // What the bar reads goes in the first round; the list itself once the address stands.
        $this->bars->ask($list, $query);
        $bar = $this->bars->bar($list, $query, $view);
        if ($bar->openView !== $view) {
            return new RedirectResponse($this->bars->address($list, $query, null), 303);
        }
        $cases = $this->cases->page($query);
        $refusal = $cases instanceof Refusal ? $this->refusals->forPerson($cases, 'listRecoveryCases') : null;
        $keys = [];
        $caseLinks = [];
        $mayView = $this->access->mayCall('readRecoveryCase');
        foreach ($cases instanceof Refusal ? [] : $cases->items as $case) {
            if (BillingWords::caseIsOpen($case->standing) && $case->hold === null) {
                $keys[$case->id] = $this->keys->forForm($request, self::reminderForm($case->id));
            }
            if ($mayView) {
                $caseLinks[$case->id] = $this->urls->route('admin.recoveryCases.show', ['recoveryCaseId' => $case->id, ...$bar->from]);
            }
        }
        $filters = $query->withoutPage();

        return new Response($this->views->make('admin.money.recovery.index', [
            'cases' => $cases instanceof Refusal ? null : $cases,
            'refusal' => $refusal,
            'bar' => $bar,
            'everyOpen' => $filters === [] || $filters === ['standing' => RecoveryCaseList::openQuery()['standing']],
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'kept' => $filters,
            'today' => $this->days->today(),
            'caseLinks' => $caseLinks,
            'reminderKeys' => $keys,
        ])->render(), $refusal === null ? 200 : AdminResponses::statusOf($refusal));
    }
}
