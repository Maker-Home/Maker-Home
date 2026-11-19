<?php

declare(strict_types=1);

namespace App\Http\Resources\RecurringItems;

/**
 * What a recurring item is to the caller (docs/design.md SVC-4, SVC-8, SEC-10): whether ending it would
 * take them, and what renewing it would charge them, each as the permission function answers for this
 * holding and as the scope of their token reaches the operation. Whether it may be ended is not asked of
 * where it stands: a holding that is ended already says so by its own state.
 */
final readonly class RecurringItemYours
{
    /**
     * @param  bool  $mayEnd  Whether the caller may end it: its holder, the person who pays for it, a stop link for this donation, or a caller whose roles give ending any holding; false for any other caller.
     * @param  ?RecurringItemRenewal  $renewal  What renewing it now would charge the caller; null where it is not renewable, or the caller may not renew it.
     */
    public function __construct(
        public bool $mayEnd,
        public ?RecurringItemRenewal $renewal,
    ) {}
}
