<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\Memberships\GraceExtensions;
use App\Models\Memberships\GraceExtension;
use App\Models\Memberships\Membership;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;

/**
 * The admins' extensions of the grace of memberships, as standing and the answers read them
 * (docs/design.md PAY-26, MEM-6, P6): each membership's rows, the oldest first, each applying from the
 * moment it was made. Standing reads them inside the statement that reads the paid spans
 * ({@see getHistoryQuery()}); every other read takes one statement for any number of memberships. While the
 * migration that adds the table is pending ({@see GraceExtensionsTable}), no membership has one, so
 * standing is read as before. It writes nothing; {@see GraceExtensionWriter} does.
 */
final readonly class GraceExtensionService implements GraceExtensions
{
    /**
     * @param  GraceExtensionsTable  $table  Whether the table is there yet.
     * @param  MembershipDays  $days  The organization's day a row was made on.
     */
    public function __construct(
        private GraceExtensionsTable $table,
        private MembershipDays $days,
    ) {}

    /**
     * The day grace ends for each membership whose grace was extended at a moment: the last day the newest
     * row made by then names, where it is an extension.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @param  \DateTimeImmutable  $at  The moment: a row made after it is not yet in force.
     * @return array<int, string> By the membership's row key; one with none, or whose newest is a clearing, is left out.
     */
    #[\Override]
    public function getGraceEndDates(array $memberships, \DateTimeImmutable $at): array
    {
        $newest = [];
        foreach ($this->rowsOf($memberships) as $row) {
            if ($row->created_at <= $at) {
                $newest[$row->membership_id] = $row->until;
            }
        }

        return array_filter($newest, static fn (?string $until): bool => $until !== null);
    }

    /**
     * Each membership's rows, the oldest first.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return array<int, list<array{key: int, madeAt: \DateTimeImmutable, from: string, until: ?string}>> By the membership's row key; one with none is left out.
     */
    #[\Override]
    public function getHistoriesByMembership(array $memberships): array
    {
        $histories = [];
        foreach ($this->rowsOf($memberships) as $row) {
            $histories[$row->membership_id][] = ['key' => $row->id, 'madeAt' => $row->created_at, 'from' => $this->days->dayOf($row->created_at), 'until' => $row->until];
        }

        return $histories;
    }

    /**
     * The rows of some memberships, to be read with their paid spans in one statement.
     *
     * @param  list<int>  $membershipKeys  The memberships' row keys.
     */
    #[\Override]
    public function getHistoryQuery(array $membershipKeys): ?Builder
    {
        if ($membershipKeys === [] || ! $this->table->isThere()) {
            return null;
        }

        return GraceExtension::query()->getQuery()
            ->selectRaw("'".self::ROW_TYPE."' as row_type, id, membership_id, null::date as starts_on, null::date as paid_through, until, created_at as made_at, null::text as recorded_by")
            ->whereIn('membership_id', $membershipKeys);
    }

    /**
     * One row of that query.
     *
     * @param  object  $row  A row whose `row_type` is the extensions'.
     * @return array{key: int, madeAt: \DateTimeImmutable, from: string, until: ?string}
     *
     * @throws \LogicException When the row is not an extension's.
     */
    #[\Override]
    public function readHistoryRow(object $row): array
    {
        $key = $row->id ?? null;
        if (($row->row_type ?? null) !== self::ROW_TYPE || ! is_string($row->made_at ?? null) || ! is_int($key)) {
            throw new \LogicException('The row is not an extension of grace.');
        }
        $madeAt = new \DateTimeImmutable($row->made_at);
        $until = $row->until ?? null;

        return ['key' => $key, 'madeAt' => $madeAt, 'from' => $this->days->dayOf($madeAt), 'until' => is_string($until) ? $until : null];
    }

    /**
     * Some rows by their keys, each read once.
     *
     * @param  list<int>  $keys  The rows' keys.
     * @return array<int, GraceExtension> By the row's key.
     */
    public function byKeys(array $keys): array
    {
        if ($keys === [] || ! $this->table->isThere()) {
            return [];
        }

        return GraceExtension::query()->whereKey(array_values(array_unique($keys)))->get()->keyBy('id')->all();
    }

    /**
     * The newest row of one membership, whatever it says; null where it has none.
     *
     * @param  Membership  $membership  The membership.
     */
    public function newestOf(Membership $membership): ?GraceExtension
    {
        if (! $this->table->isThere()) {
            return null;
        }

        return GraceExtension::query()->where('membership_id', $membership->id)->orderByDesc('id')->first();
    }

    /**
     * Every row of some memberships, in the order they were made, in one statement; none while the table
     * is not there.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return Collection<int, GraceExtension>
     */
    private function rowsOf(array $memberships): Collection
    {
        if ($memberships === [] || ! $this->table->isThere()) {
            return new Collection;
        }

        return GraceExtension::query()->whereIn('membership_id', array_map(static fn (Membership $membership): int => $membership->id, $memberships))->orderBy('id')->get();
    }
}
