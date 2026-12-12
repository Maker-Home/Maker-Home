<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\LegacySubscriptions;

use App\Http\Requests\LegacySubscriptions\ListLegacySubscriptionsRequest;
use App\Http\Resources\LegacySubscriptions\LegacySubscription;
use App\Services\LegacySubscriptions\LegacySubscriptionListing;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the subscriptions that payment companies run themselves for memberships (docs/design.md PAY-53,
 * PAY-58, MIG-35): the treasurer's page of subscriptions reads it to set them beside the payment company's
 * own list and to follow up the late ones. It is kept to a person, a status, how each was linked and
 * whether its payment is late, each if wanted, and is ordered by the name of the person each pays for. A
 * row names its person whole with their money, so it is given only to a caller who may see both.
 */
final readonly class ListLegacySubscriptions
{
    /**
     * @param  LegacySubscriptionListing  $listing  Reads the list.
     */
    public function __construct(private LegacySubscriptionListing $listing) {}

    /**
     * One page of it.
     *
     * @param  ListLegacySubscriptionsRequest  $request  The filters and the page.
     * @return Page<LegacySubscription>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListLegacySubscriptionsRequest $request): Page|Refusal
    {
        return $this->listing->page($request->filter(), $request->page(), Caller::of($request));
    }
}
