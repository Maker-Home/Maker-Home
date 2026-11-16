<?php

declare(strict_types=1);

namespace App\Support\Claims;

use App\Enums\Claims\ClaimHeldBack;
use App\Enums\Claims\ClaimState;
use App\Models\People\Person;

/**
 * Where one person the move brought stands in claiming their record (docs/design.md MIG-4, W-72), as
 * the claims part works it out now.
 */
final readonly class ClaimStateView
{
    /**
     * @param  Person  $person  The person.
     * @param  ClaimState  $state  Where they stand.
     * @param  ?ClaimHeldBack  $heldBack  Why no invitation goes to them now; null where one may.
     * @param  ?\DateTimeImmutable  $invitedAt  When they were last invited; null for never.
     * @param  ?\DateTimeImmutable  $linkExpiresAt  When the last link sent to them runs out; null where none was sent.
     */
    public function __construct(
        public Person $person,
        public ClaimState $state,
        public ?ClaimHeldBack $heldBack,
        public ?\DateTimeImmutable $invitedAt,
        public ?\DateTimeImmutable $linkExpiresAt,
    ) {}
}
