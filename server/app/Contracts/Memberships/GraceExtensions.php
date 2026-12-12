<?php

declare(strict_types=1);

namespace App\Contracts\Memberships;

use App\Models\Memberships\Membership;
use Illuminate\Database\Query\Builder;

/**
 * Where an admin moved the day grace ends for a membership (docs/design.md PAY-26, MEM-17): standing asks
 * it, and nothing else moves that day. It writes nothing. Standing answers a past moment from what held
 * then: a row applies from the moment it was made, so a moment before it, earlier the same day included,
 * is answered without it, and one made later does not rewrite past standing. A page of people is answered
 * in one read, so it takes a list, and standing reads the rows inside the statement that reads the paid
 * spans ({@see getHistoryQuery()}), so a reading of standing costs no statement more for them.
 *
 * Each row is given as `array{key: int, madeAt: \DateTimeImmutable, from: string, until: ?string}`: its row
 * key, the moment it was made, the organization's day of that moment, and its last day of grace, null for
 * a clearing.
 *
 * Until the membership changes part binds its own, the default answers that no grace was moved.
 */
interface GraceExtensions
{
    /** The columns of a row the query beside the paid spans selects, in order; the spans' side selects the same. */
    public const array BESIDE_COLUMNS = ['row_type', 'id', 'membership_id', 'starts_on', 'paid_through', 'until', 'made_at', 'recorded_by'];

    /** The `row_type` of a row of an extension in that query. */
    public const string ROW_TYPE = 'extension';

    /**
     * The day grace ends for each membership whose grace was moved, as it stood at a moment: the day the
     * newest row made by that moment names, where it is an extension.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @param  \DateTimeImmutable  $at  The moment: an extension recorded after it is not yet in force.
     * @return array<int, string> The last day of grace, `Y-m-d`, by the membership's row key; a membership
     *                            whose grace was not moved at that moment, so that it ends when its plan
     *                            says, is left out.
     */
    public function getGraceEndDates(array $memberships, \DateTimeImmutable $at): array;

    /**
     * Each membership's extensions and clearings, the oldest first, read on their own in one statement.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return array<int, list<array{key: int, madeAt: \DateTimeImmutable, from: string, until: ?string}>> By the membership's row key; a membership with none is left out.
     */
    public function getHistoriesByMembership(array $memberships): array;

    /**
     * The rows of some memberships as a query to be read in one statement with their paid spans, by
     * `UNION ALL`: it selects {@see BESIDE_COLUMNS}, `row_type` being {@see ROW_TYPE}. Null where there is
     * nothing to read, as while the table is not there yet.
     *
     * @param  list<int>  $membershipKeys  The memberships' row keys.
     */
    public function getHistoryQuery(array $membershipKeys): ?Builder;

    /**
     * One row of that query as standing reads it.
     *
     * @param  object  $row  A row whose `row_type` is {@see ROW_TYPE}.
     * @return array{key: int, madeAt: \DateTimeImmutable, from: string, until: ?string}
     */
    public function readHistoryRow(object $row): array;
}
