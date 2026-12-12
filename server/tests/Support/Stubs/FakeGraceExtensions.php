<?php

declare(strict_types=1);

namespace Tests\Support\Stubs;

use App\Contracts\Memberships\GraceExtensions;
use App\Models\Memberships\Membership;
use Illuminate\Database\Query\Builder;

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
    public function getGraceEndDates(array $memberships, \DateTimeImmutable $at): array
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

    /**
     * Each move it was told of, the oldest first, from the day it was made, read in UTC.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return array<int, list<array{key: int, madeAt: \DateTimeImmutable, from: string, until: ?string}>>
     */
    #[\Override]
    public function getHistoriesByMembership(array $memberships): array
    {
        $histories = [];
        foreach ($memberships as $membership) {
            $key = (int) $membership->getKey();
            foreach ($this->moves[$key] ?? [] as $index => $move) {
                $histories[$key][] = ['key' => $index + 1, 'madeAt' => $move['madeAt'], 'from' => $move['madeAt']->format('Y-m-d'), 'until' => $move['lastDay']];
            }
        }

        return $histories;
    }

    /**
     * The moves are kept here and not in the database, so there is nothing to read beside the spans.
     *
     * @param  list<int>  $membershipKeys  The memberships' row keys.
     */
    #[\Override]
    public function getHistoryQuery(array $membershipKeys): ?Builder
    {
        return null;
    }

    /**
     * A row as the real query would give it.
     *
     * @param  object  $row  A row with `id`, `made_at` and `until`.
     * @return array{key: int, madeAt: \DateTimeImmutable, from: string, until: ?string}
     */
    #[\Override]
    public function readHistoryRow(object $row): array
    {
        $madeAt = new \DateTimeImmutable((string) ($row->made_at ?? 'now'));
        $until = $row->until ?? null;

        return ['key' => (int) ($row->id ?? 0), 'madeAt' => $madeAt, 'from' => $madeAt->format('Y-m-d'), 'until' => is_string($until) ? $until : null];
    }
}
