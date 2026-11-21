<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\LegacySubscriptions;

use App\Http\Resources\LegacySubscriptions\LegacySubscriptionComparison;
use App\Services\LegacySubscriptions\LegacySubscriptionComparison as Comparison;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Read the legacy subscriptions on record set beside the ones the payment companies run themselves
 * (docs/design.md MIG-35, PAY-52): for each payment plugin that reads its company's subscription payments,
 * how many subscriptions, of what amounts and what intervals, are live there and active here, and each
 * difference between the two, to be explained before the move. It only reads, and records nobody acting. A
 * difference about a person is given only to a caller who may see that person's name and money, and one
 * about a subscription no record here has only to a caller who may also see the payments that matched no
 * member.
 */
final readonly class ReadLegacySubscriptionComparison
{
    /**
     * @param  Comparison  $comparison  Works it out.
     */
    public function __construct(private Comparison $comparison) {}

    /**
     * The comparison, worked out now.
     *
     * @param  Request  $request  The call, which takes no input.
     */
    public function __invoke(Request $request): LegacySubscriptionComparison
    {
        return $this->comparison->compare(Caller::of($request));
    }
}
