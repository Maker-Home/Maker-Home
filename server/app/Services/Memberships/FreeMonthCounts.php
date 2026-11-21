<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Enums\Ledger\InvoiceLineType;
use App\Models\Memberships\FreeMonthGrant;
use App\Models\Memberships\Membership;
use App\Support\Ledger\FiguresQuery;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * How many free months each membership has used and has left (docs/design.md PAY-73, P6), worked out at each
 * read and never stored. A month is used by each of the membership's term lines that carries a price change
 * by the rule {@see FreeMonthService::RULE}, a line voided whole left out, as the ledger's one decider of a
 * line's figures says ({@see FiguresQuery::lineFigures()}). The used months are counted against the grants
 * not taken back, the oldest first, so a grant has a month used once every grant before it is used up; what
 * is left is the months of those grants less what is used, never below nothing. Each answer for any number of
 * memberships is read in the same statements. It writes nothing.
 */
final readonly class FreeMonthCounts
{
    /**
     * @param  ConnectionResolverInterface  $connections  The database read. Its default connection is asked at each call.
     */
    public function __construct(private ConnectionResolverInterface $connections) {}

    /**
     * The months left of each of some memberships, in two statements however many they are.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return array<int, int> By the membership's row key; every membership is in it, one with none left at 0.
     */
    public function leftOf(array $memberships): array
    {
        if ($memberships === []) {
            return [];
        }
        $keys = array_map(static fn (Membership $membership): int => $membership->id, $memberships);
        $given = [];
        foreach ($this->connections->connection()->table('free_month_grants')->whereIn('membership_id', $keys)->whereNull('taken_back_at')
            ->groupBy('membership_id')->selectRaw('membership_id, sum(months) as months')->get() as $row) {
            $given[(int) $row->membership_id] = (int) $row->months;
        }
        $used = $given === [] ? [] : $this->usedOf(array_values(array_filter($memberships, static fn (Membership $membership): bool => isset($given[$membership->id]))));
        $left = [];
        foreach ($keys as $key) {
            $left[$key] = max(0, ($given[$key] ?? 0) - ($used[$key] ?? 0));
        }

        return $left;
    }

    /**
     * The reason of each month left of each of some memberships, in the order the months are used: the used
     * months counted against the grants not taken back, the oldest first, and each month after them read
     * from the grant it is of. A renewal a free month covers says the first.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return array<int, list<string>> By the membership's row key; every membership is in it, one with none left empty.
     */
    public function reasonsLeftOf(array $memberships): array
    {
        if ($memberships === []) {
            return [];
        }
        $byKey = [];
        foreach ($memberships as $membership) {
            $byKey[$membership->id] = $membership;
        }
        $reasons = array_fill_keys(array_keys($byKey), []);
        $grants = FreeMonthGrant::query()->whereIn('membership_id', array_keys($byKey))->whereNull('taken_back_at')->orderBy('id')->get(['id', 'membership_id', 'months', 'reason']);
        if ($grants->isEmpty()) {
            return $reasons;
        }
        $used = $this->usedOf(array_values(array_filter($byKey, static fn (Membership $membership): bool => $grants->contains('membership_id', $membership->id))));
        foreach ($grants as $grant) {
            $counted = min($grant->months, $used[$grant->membership_id] ?? 0);
            $used[$grant->membership_id] = ($used[$grant->membership_id] ?? 0) - $counted;
            for ($month = $counted; $month < $grant->months; $month++) {
                $reasons[$grant->membership_id][] = $grant->reason;
            }
        }

        return $reasons;
    }

    /**
     * The months used of each of some memberships, in one statement.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return array<int, int> By the membership's row key; every membership is in it, one with none used at 0.
     */
    public function usedOf(array $memberships): array
    {
        if ($memberships === []) {
            return [];
        }
        $byPublicId = [];
        foreach ($memberships as $membership) {
            $byPublicId[$membership->public_id] = $membership->id;
        }
        $used = array_fill_keys(array_values($byPublicId), 0);
        $database = $this->connections->connection();
        $lines = $this->usingLines(array_keys($byPublicId));
        $rows = $database->table('invoice_lines as l')
            ->joinSub(FiguresQuery::lineFigures($database, $lines), 'f', 'f.id', '=', 'l.id')
            ->where('f.void', 0)
            ->groupBy('l.for_record')
            ->selectRaw('l.for_record, count(*) as used')
            ->get();
        foreach ($rows as $row) {
            $key = $byPublicId[(string) $row->for_record] ?? null;
            if ($key !== null) {
                $used[$key] = (int) $row->used;
            }
        }

        return $used;
    }

    /**
     * The months used of each of some grants of one membership, the used months of the membership counted
     * against its grants not taken back, the oldest first. A grant taken back has none used.
     *
     * @param  Membership  $membership  The membership.
     * @param  list<FreeMonthGrant>  $grants  Some of its grants.
     * @return array<int, int> By the grant's row key.
     */
    public function usedByGrant(Membership $membership, array $grants): array
    {
        if ($grants === []) {
            return [];
        }
        $left = $this->usedOf([$membership])[$membership->id];
        $counted = [];
        foreach (FreeMonthGrant::query()->where('membership_id', $membership->id)->whereNull('taken_back_at')->orderBy('id')->get(['id', 'months']) as $grant) {
            $counted[$grant->id] = min($grant->months, $left);
            $left -= $counted[$grant->id];
        }
        $byGrant = [];
        foreach ($grants as $grant) {
            $byGrant[$grant->id] = $counted[$grant->id] ?? 0;
        }

        return $byGrant;
    }

    /**
     * The row keys of the term lines of some memberships that carry a free month's price change, as a query.
     *
     * @param  list<string>  $membershipIds  The memberships' public ids, which a term line names.
     */
    private function usingLines(array $membershipIds): QueryBuilder
    {
        return $this->connections->connection()->table('invoice_lines')
            ->where('type', InvoiceLineType::MembershipTerm->value)
            ->whereIn('for_record', $membershipIds)
            ->whereExists(static fn (QueryBuilder $changes): QueryBuilder => $changes->selectRaw('1')->from('invoice_line_price_changes')
                ->whereColumn('invoice_line_price_changes.invoice_line_id', 'invoice_lines.id')
                ->where('invoice_line_price_changes.rule', FreeMonthService::RULE))
            ->select('id');
    }
}
