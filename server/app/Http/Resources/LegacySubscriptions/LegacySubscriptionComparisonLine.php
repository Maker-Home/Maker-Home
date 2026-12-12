<?php

declare(strict_types=1);

namespace App\Http\Resources\LegacySubscriptions;

use App\Enums\LegacySubscriptions\LegacySubscriptionComparisonMeasure;
use App\Http\Resources\Memberships\Money;

/**
 * One counted line of the comparison (docs/design.md MIG-35): how many of the payment company's live
 * subscriptions, and how many of the active subscriptions on record, a measure counts. It names nobody.
 */
final readonly class LegacySubscriptionComparisonLine
{
    /**
     * @param  LegacySubscriptionComparisonMeasure  $measure  What it counts.
     * @param  ?Money  $amount  The amount it counts, for a line by amount; null otherwise.
     * @param  ?int  $intervalMonths  The interval it counts, in months, for a line by interval; null otherwise.
     * @param  int  $atProvider  How many live subscriptions at the payment company it counts.
     * @param  int  $here  How many active subscriptions on record it counts.
     */
    public function __construct(
        public LegacySubscriptionComparisonMeasure $measure,
        public ?Money $amount,
        public ?int $intervalMonths,
        public int $atProvider,
        public int $here,
    ) {}
}
