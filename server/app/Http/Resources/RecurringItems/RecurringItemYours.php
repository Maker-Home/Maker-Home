<?php

declare(strict_types=1);

namespace App\Http\Resources\RecurringItems;

/**
 * What a recurring item is to the caller (docs/design.md SVC-8, SEC-10): whether ending it would take
 * them, as the permission function answers for this holding and as the scope of their token reaches the
 * operation that ends it. Where the holding stands is no part of it: a holding that is ended already says
 * so by its own state.
 */
final readonly class RecurringItemYours
{
    /**
     * @param  bool  $mayEnd  Whether the caller may end it: its holder, the person who pays for it, a stop link for this donation, or a caller whose roles give ending any holding; false for a personal token, whose scope ending does not take, and for any other caller.
     */
    public function __construct(
        public bool $mayEnd,
    ) {}
}
