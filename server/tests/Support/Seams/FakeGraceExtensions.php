<?php

declare(strict_types=1);

namespace Tests\Support\Seams;

use App\Contracts\Memberships\GraceExtensions;
use App\Models\Memberships\Membership;

/**
 * Grace a test moves: the last day of grace it set for each membership, by the membership's id.
 */
final class FakeGraceExtensions implements GraceExtensions
{
    /** @var array<string, string> The last day of grace, `Y-m-d`, by the membership's public id. */
    private array $endsOn = [];

    /**
     * Move a membership's grace to end on a day.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $lastDay  The last day of grace, `Y-m-d`.
     */
    public function extend(Membership $membership, string $lastDay): void
    {
        $this->endsOn[$membership->public_id] = $lastDay;
    }

    /**
     * The day it was moved to, if it was.
     *
     * @param  Membership  $membership  The membership.
     */
    #[\Override]
    public function graceEndsOn(Membership $membership): ?string
    {
        return $this->endsOn[$membership->public_id] ?? null;
    }
}
