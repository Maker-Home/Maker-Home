<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\LegacySubscriptions;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\LegacySubscriptions\LegacySubscriptionReport;
use App\Models\LegacySubscriptions\LegacySubscription;
use App\Services\LegacySubscriptions\LegacySubscriptionListing;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List what the payment company reported of a subscription it runs itself (PAY-53,
 * PAY-56): its history, the newest by the company's own time first. Each report is kept once, in the
 * system's own terms. A subscription the company has named by no id yet has none.
 */
final readonly class ListLegacySubscriptionReports
{
    /**
     * @param  LegacySubscriptionListing  $listing  Reads the history.
     */
    public function __construct(private LegacySubscriptionListing $listing) {}

    /**
     * One page of it.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  LegacySubscription  $legacySubscriptionId  The subscription the path named.
     * @return Page<LegacySubscriptionReport>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, LegacySubscription $legacySubscriptionId): Page|Refusal
    {
        return $this->listing->reports($legacySubscriptionId, $request->page());
    }
}
