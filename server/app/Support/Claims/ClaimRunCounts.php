<?php

declare(strict_types=1);

namespace App\Support\Claims;

use App\Enums\Claims\ClaimHeldBack;

/**
 * What a run of invitations to claim did, or would do on a dry run (docs/design.md MIG-4, W-72).
 */
final readonly class ClaimRunCounts
{
    /**
     * @param  bool  $dryRun  Whether it sent nothing.
     * @param  int  $considered  How many people the run looked at: those it sends to by their state.
     * @param  int  $invited  How many it invited, or would invite.
     * @param  int  $leftForLater  How many it would have invited past the most it sends.
     * @param  array<string, int>  $heldBack  How many it held back, by {@see ClaimHeldBack} value.
     */
    public function __construct(
        public bool $dryRun,
        public int $considered,
        public int $invited,
        public int $leftForLater,
        public array $heldBack,
    ) {}
}
