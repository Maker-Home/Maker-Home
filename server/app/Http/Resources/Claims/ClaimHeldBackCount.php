<?php

declare(strict_types=1);

namespace App\Http\Resources\Claims;

use App\Enums\Claims\ClaimHeldBack;

/**
 * How many people a run of invitations held back for one reason (docs/design.md MIG-4, W-72).
 */
final readonly class ClaimHeldBackCount
{
    /**
     * @param  ClaimHeldBack  $reason  Why.
     * @param  int  $count  How many.
     */
    public function __construct(
        public ClaimHeldBack $reason,
        public int $count,
    ) {}
}
