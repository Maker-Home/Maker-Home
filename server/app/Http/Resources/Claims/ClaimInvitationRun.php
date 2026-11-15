<?php

declare(strict_types=1);

namespace App\Http\Resources\Claims;

use App\Enums\Claims\ClaimHeldBack;
use App\Support\Claims\ClaimRunCounts;

/**
 * What a run of invitations to claim did, or would do on a dry run (docs/design.md MIG-4, W-72): its
 * counts, and nobody by name. The invitations themselves are sent by workers after it answers.
 */
final readonly class ClaimInvitationRun
{
    /**
     * @param  bool  $dryRun  Whether it sent nothing.
     * @param  int  $considered  How many people it looked at: those it sends to by their state, with those it held back.
     * @param  int  $invited  How many it invited, or would invite.
     * @param  int  $leftForLater  How many it would have invited past the most it sends, for a later run.
     * @param  list<ClaimHeldBackCount>  $heldBack  How many it held back, by reason.
     */
    public function __construct(
        public bool $dryRun,
        public int $considered,
        public int $invited,
        public int $leftForLater,
        public array $heldBack,
    ) {}

    /**
     * The answer for a run's counts.
     *
     * @param  ClaimRunCounts  $counts  The counts.
     */
    public static function of(ClaimRunCounts $counts): self
    {
        $heldBack = [];
        foreach ($counts->heldBack as $reason => $count) {
            $heldBack[] = new ClaimHeldBackCount(ClaimHeldBack::from($reason), $count);
        }

        return new self($counts->dryRun, $counts->considered, $counts->invited, $counts->leftForLater, $heldBack);
    }
}
