<?php

declare(strict_types=1);

namespace Tests\Support\Seams;

use App\Contracts\Memberships\GraceExtensions;
use App\Models\Memberships\Membership;

/**
 * Grace a test moves: each move it was told of, with the moment it was made, so that a moment before a
 * move is answered without it and a later move replaces an earlier one.
 */
final class FakeGraceExtensions implements GraceExtensions
{
    /** @var array<int, list<array{madeAt: \DateTimeImmutable, lastDay: string}>> Each move, in the order made, by the membership's row key. */
    private array $moves = [];

    /**
     * Move a membership's grace to end on a day, as from a moment.
     *
     * @param  Membership  $membership  The membership, saved.
     * @param  string  $lastDay  The last day of grace, `Y-m-d`.
     * @param  \DateTimeImmutable  $madeAt  When the move was made.
     */
    public function extend(Membership $membership, string $lastDay, \DateTimeImmutable $madeAt): void
    {
        $this->moves[(int) $membership->getKey()][] = ['madeAt' => $madeAt, 'lastDay' => $lastDay];
    }

    /**
     * The day each was moved to at the moment, where it was.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, string>
     */
    #[\Override]
    public function graceEndsOn(array $memberships, \DateTimeImmutable $at): array
    {
        $endsOn = [];
        foreach ($memberships as $membership) {
            $key = (int) $membership->getKey();
            foreach ($this->moves[$key] ?? [] as $move) {
                if ($move['madeAt'] <= $at) {
                    $endsOn[$key] = $move['lastDay'];
                }
            }
        }

        return $endsOn;
    }
}
