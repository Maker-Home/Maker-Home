<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Audit;

use App\ApiClient\AuditEntry;
use App\ApiClient\AuditEntryList;
use App\ApiClient\AuditTransaction;
use App\ApiClient\AuditTransactionList;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Services\SignIn\TokenChoices;
use App\Support\Admin\FormFaults;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/audit`: the audit trail (docs/design.md AUD-1, AUD-7, ADM-1, listAuditTransactions), one
 * row for each transaction, the newest first, or, filtered to one transaction, that transaction's entries
 * one by one under its header, read once from `listAuditTransactions`, the entries read by
 * `listAuditEntries` under every filter of the address and paged; drawn from what the list declares ({@see AuditList}): its address is read by the list's reader,
 * and the API is asked with that, each day as the moment it begins in the organization's time zone, paged
 * by its cursor. Over the entries stands the list's bar ({@see ListBars}): Views, with the built-in views
 * and the saved views of the report `auditTrail`, which takes every filter of the list; then the bar's one
 * form, with Entry type, When, Done by and Add filter, sent by its one Apply; then Clear all. An address the reader had to mend is answered with a redirect to the
 * address as mended before anything is read for the bar. A refusal, a filter the API finds at fault among
 * them, is shown above the entries in the API's words, on a page answered with the status that refusal has
 * on every screen ({@see AdminResponses::statusOf()}). Entries are only ever added: the page offers nothing
 * that changes one. What the personal token an entry was made with could do is put in words from the
 * server's list of the choices, read only where such a token on the page was limited.
 */
final readonly class ListAuditEntries
{
    /**
     * @param  AuditList  $entries  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  RefusalsForPeople  $refusals  Makes a refusal fit to show.
     * @param  Session  $session  The browser's session, which holds the refusal of a view's form.
     * @param  Factory  $views  Blade.
     * @param  TokenChoices  $choices  What an entry's personal token could do, in words.
     * @param  CurrentPerson  $person  Who reads, whose list of the choices gives those words.
     */
    public function __construct(
        private AuditList $entries,
        private ListRegistry $lists,
        private ListBars $bars,
        private RefusalsForPeople $refusals,
        private Session $session,
        private Factory $views,
        private TokenChoices $choices,
        private CurrentPerson $person,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filters and the cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $this->person->token();
        $list = $this->lists->named(AuditList::ROUTE, AuditList::OPERATION);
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
            return new RedirectResponse($this->bars->url($list, $query, null), 303);
        }
        $transactionId = $query->get('transactionId');
        $entries = $transactionId === null ? $this->entries->page($query) : $this->entries->entriesOfTransaction($query);
        $header = $transactionId === null ? null : $this->entries->transaction($transactionId);
        $header = $header instanceof AuditTransactionList ? ($header->items[0] ?? null) : null;
        $refusal = $entries instanceof Refusal ? $this->refusals->forPerson($entries, $transactionId === null ? AuditList::OPERATION : 'listAuditEntries') : null;
        $filters = $query->withoutPage();
        $items = $entries instanceof AuditTransactionList || $entries instanceof AuditEntryList ? $entries->items : [];
        $made = array_values(array_filter($items, static fn (AuditTransaction|AuditEntry $row): bool => $row->credential->personalToken !== null));
        $choices = $this->choices->wordsFor($this->person->id() ?? '', array_map(static fn (AuditTransaction|AuditEntry $row): array => $row->credential->scopes, $made));

        return new Response($this->views->make('admin.audit.index', [
            'entries' => $entries instanceof Refusal ? null : $entries,
            'refusal' => $refusal,
            'bar' => $bar,
            'filtered' => $filters !== [],
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'kept' => $filters,
            'faults' => FormFaults::fromSession($this->session),
            'choices' => $choices,
            'transactionId' => $transactionId,
            'header' => $header,
        ])->render(), $refusal === null ? 200 : AdminResponses::statusOf($refusal));
    }
}
