<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\BillingSwitch;

use App\ApiClient\MembershipBiller;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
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
 * `GET /admin/billingSwitch/storage`: the Storage billed at the store tab of the Billing switch page
 * (docs/design.md MIG-28, listRecurringItems with `billedBy=importSource`): each holding the store still
 * bills, with its holder, its item, its unit and the day it was counted as paid through, a page of the
 * API's list at a time, drawn from what the list declares ({@see StorageAtTheStoreList}): its address is
 * read by the list's reader, who bills each holding fixed to the store whatever the address says, and the
 * API is asked with that. Over the rows stands the list's bar ({@see ListBars}): Views, with the saved
 * views of the report `recurringItemList`; then the bar's one form, with Status, Included and Add filter,
 * sent by its one Apply; then Clear all. Export of the report stands in the page's header, with who bills
 * it among its filters. An address the reader had to mend is answered with a redirect to the address as
 * mended before anything is read for the bar. Each row's Switch ({@see SetStorageBiller}) stands behind the kit's "are you
 * sure", which asks the day the store is paid through now and says what follows; it acts in place and
 * redraws the rows ({@see self::ROWS}), from which the row then leaves. After a refusal the row's box is
 * drawn open with the server's words and the day typed. Switch is drawn disabled for a person who may not
 * switch billing. A refusal of the list is shown in its place, in the API's words.
 */
final readonly class ListStorageAtTheStore
{
    /** The part every press of a row redraws: the rows with their pager. */
    public const string ROWS = 'storageRows';

    /**
     * @param  StorageAtTheStoreList  $storage  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  CurrentPerson  $person  Who is calling, for what they may do.
     * @param  RefusalsForPeople  $refusals  A refused list, as the page shows it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private StorageAtTheStoreList $storage,
        private ListRegistry $lists,
        private ListBars $bars,
        private CurrentPerson $person,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filters and the page's cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $list = $this->lists->named(StorageAtTheStoreList::ROUTE);
        $given = [...$request->query->all(), StorageAtTheStoreList::BILLED_BY => MembershipBiller::ImportSource->value];
        $query = StorageAtTheStoreList::fixed($list, $this->bars->shownOnly($list, ListReader::read($list, $given)));
        $asked = FormInput::query($request, ListDeclaration::VIEW);
        $view = $asked !== null && $this->bars->namesView($list, $asked) ? $asked : null;
        $mended = $this->bars->mended($list, $given, $query, $view);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }
        $bar = $this->bars->bar($list, $query, $view);
        if ($bar->openView !== $view) {
            return new RedirectResponse($this->bars->address($list, $query, null), 303);
        }
        $rows = $this->storage->page($query);
        $refusal = $rows instanceof Refusal ? $this->refusals->forPerson($rows, 'listRecurringItems') : null;
        $filters = $query->without([StorageAtTheStoreList::BILLED_BY])->withoutPage();

        return new Response($this->views->make('admin.billingSwitch.storage', [
            'holdings' => $rows instanceof Refusal ? null : $rows,
            'refusal' => $refusal,
            'bar' => $bar,
            'filtered' => $filters !== [],
            'kept' => $filters,
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'mayManage' => $this->person->holds(PermissionKey::MoneySwitchManage),
        ])->render(), $refusal === null ? 200 : AdminAnswers::statusOf($refusal));
    }
}
