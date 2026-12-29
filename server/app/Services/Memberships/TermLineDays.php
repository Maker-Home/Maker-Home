<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Memberships\PeriodSource;
use App\Models\Ledger\InvoiceLine;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;

/**
 * The days a line of a membership's term paid for (MEM-24, PAY-38): the one reader of them.
 * A line with both days paid for those. A first term that waited for a program has a first day and no last
 * day on its line, which is append-only, so its days are read from the span its payment recorded from that
 * first day: the span's latest correction gives the last day once the term has started, and none while it
 * waits. Worked out when asked, in a fixed number of statements however many lines.
 */
final readonly class TermLineDays
{
    /**
     * @param  PeriodCorrections  $corrections  The day each span now ends.
     */
    public function __construct(private PeriodCorrections $corrections) {}

    /**
     * The days each of some lines paid for, by the line's row key: its own days, or for an open membership
     * term the span's; a line that pays for no days is left out.
     *
     * @param  list<InvoiceLine>  $lines  The lines.
     * @return array<int, array{startsOn: string, endsOn: ?string}> The last day null for a first term that still waits.
     */
    public function of(array $lines): array
    {
        $days = [];
        $open = [];
        foreach ($lines as $line) {
            if ($line->term_starts_on === null) {
                continue;
            }
            if ($line->term_ends_on !== null) {
                $days[$line->id] = ['startsOn' => $line->term_starts_on, 'endsOn' => $line->term_ends_on];
            } elseif ($line->type === InvoiceLineType::MembershipTerm) {
                $open[$line->id] = ['forRecord' => $line->for_record, 'startsOn' => $line->term_starts_on];
            }
        }
        foreach ($this->openEnds($open) as $lineKey => $endsOn) {
            $days[$lineKey] = ['startsOn' => $open[$lineKey]['startsOn'], 'endsOn' => $endsOn];
        }

        return $days;
    }

    /**
     * The last day of each of some open lines of a membership's first term: its span's latest correction, null
     * while the term waits, where no span of it is recorded (a line not paid yet), or where its span is withdrawn.
     *
     * @param  array<int, array{forRecord: string, startsOn: string}>  $open  Each line's membership public id and first day, by the line's row key.
     * @return array<int, ?string> By the line's row key.
     */
    public function openEnds(array $open): array
    {
        if ($open === []) {
            return [];
        }
        $memberships = Membership::query()->whereIn('public_id', array_values(array_unique(array_column($open, 'forRecord'))))->pluck('id', 'public_id')->all();
        $periods = MembershipPeriod::query()
            ->whereIn('membership_id', array_values($memberships))
            ->whereNull('paid_through')
            ->where('recorded_by', PeriodSource::Payment)
            ->orderBy('id')->get();
        $byStart = [];
        foreach ($periods as $period) {
            $byStart[$period->membership_id.'/'.$period->starts_on] ??= $period->id;
        }
        $latest = $this->corrections->latest(array_values($byStart));
        $ends = [];
        foreach ($open as $lineKey => $line) {
            $membershipKey = $memberships[$line['forRecord']] ?? null;
            $periodKey = $membershipKey === null ? null : ($byStart[$membershipKey.'/'.$line['startsOn']] ?? null);
            $end = $periodKey === null ? null : ($latest[$periodKey] ?? null);
            // A withdrawn span gives no end.
            $ends[$lineKey] = PeriodCorrections::isWithdrawn($line['startsOn'], $end) ? null : $end;
        }

        return $ends;
    }
}
