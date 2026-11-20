<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\BillingSwitch;

use App\ApiClient\ApiClient;
use App\ApiClient\MembershipBiller;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/billingSwitch/storage`: the Storage billed at the store tab of the Billing switch page
 * (docs/design.md MIG-28, listRecurringItems with `billedBy=importSource`): each holding the store still
 * bills, with its holder, its item, its unit and the day it was counted as paid through, a page of the
 * API's list at a time. Each row's Switch ({@see SetStorageBiller}) stands behind the kit's "are you
 * sure", which asks the day the store is paid through now and says what follows; it acts in place and
 * redraws the rows ({@see self::ROWS}), from which the row then leaves. After a refusal the row's box is
 * drawn open with the server's words and the day typed. Switch is drawn disabled for a person who may not
 * switch billing. A refusal of the list is shown in its place, in the API's words. It makes one call.
 */
final readonly class ListStorageAtTheStore
{
    /** The part every press of a row redraws: the rows with their pager. */
    public const string ROWS = 'storageRows';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $person  Who is calling, for what they may do.
     * @param  RefusalsForPeople  $refusals  A refused list, as the page shows it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $person,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the page's cursor.
     */
    public function __invoke(Request $request): Response
    {
        $cursor = $request->query('cursor');
        $cursor = is_string($cursor) && $cursor !== '' ? $cursor : null;
        $rows = $this->api->listRecurringItems(billedBy: MembershipBiller::ImportSource, cursor: $cursor);
        $refusal = $rows instanceof Refusal ? $this->refusals->forPerson($rows, 'listRecurringItems') : null;

        return new Response($this->views->make('admin.billingSwitch.storage', [
            'holdings' => $rows instanceof Refusal ? null : $rows,
            'refusal' => $refusal,
            'cursor' => $cursor,
            'mayManage' => $this->person->holds(PermissionKey::MoneySwitchManage),
        ])->render(), $refusal === null ? 200 : AdminAnswers::statusOf($refusal));
    }
}
