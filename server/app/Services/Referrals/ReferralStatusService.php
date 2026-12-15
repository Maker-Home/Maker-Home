<?php

declare(strict_types=1);

namespace App\Services\Referrals;

use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\SettingsReader;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\Referrals\ReferralDetail;
use App\Enums\Referrals\ReferralRewardType;
use App\Enums\Referrals\ReferralSettlement;
use App\Enums\Referrals\ReferralStatus;
use App\Models\Ledger\Credit;
use App\Models\Memberships\FreeMonthGrant;
use App\Models\Memberships\Membership;
use App\Models\Referrals\Referral;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\FirstTerms;
use App\Services\Memberships\MembershipDays;
use App\Services\Memberships\MembershipPlans;
use App\Services\Memberships\TermLineDays;
use App\Support\Billing\BillingDay;
use App\Support\Ledger\FiguresQuery;
use App\Support\Memberships\MembershipDetails;
use App\Support\Memberships\Money;
use App\Support\PublicId;
use App\Support\Referrals\ReferralReward;
use App\Support\Referrals\ReferralSettings;
use App\Support\Referrals\ReferralStatusView;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Where referrals stand now (docs/design.md REF-3, REF-4, P6): the one place a referral's status, why it
 * earned nothing, the day it qualifies and the reward it gave are worked out, at each read and never stored.
 * Every list and record that answers a referral asks it here, and so does the daily job that settles them,
 * for any number of referrals at once in a fixed number of statements.
 *
 * A referral qualifies by its membership's term lines, those that name the membership. A line counts as
 * paid where it is paid in full and nothing of it was voided or refunded: money that went back, by a refund
 * or by a void that gave it back as credit, is refunded. Where the first term line spans a year, the referral
 * qualifies once that line's payment has stood {@see ReferralSettings::ANNUAL_DAYS} days unrefunded, and only
 * where its membership had not ended or lapsed by that day; where that line charged nothing it is no payment,
 * and the referral earns nothing, as not charged. Otherwise it qualifies once paid lines cover its
 * first {@see ReferralSettings::MONTHS_IN_ROW} months from the day the first line begins with no gap, at the
 * moment the last of them was paid; a line that charged nothing, one a free month, a discount, a plan priced
 * at nothing or an amount waived took the whole price of, neither counts nor breaks the run. A referral that
 * has not qualified earned nothing where a refund was recorded on one of its term lines, its membership ended
 * or it lapsed, in that order, and as a lapse where a gap broke its run, which no payment can mend; else it
 * is pending, with the day it will qualify if each coming term is paid. A settled referral
 * stands as its settlement says. A qualified referral not yet settled stays pending until the job settles it.
 * The reward is found by its source record, `referral:{public id}`, among the grants of free months and the
 * credits, whatever the setting of the reward says now.
 */
final readonly class ReferralStatusService
{
    /** The start of the source record a referral's reward names, before the referral's public id. */
    public const string SOURCE_PREFIX = 'referral:';

    /** The most months a term line is counted for: a line of this many spans a year. */
    private const int YEAR_MONTHS = 12;

    /**
     * @param  ConnectionResolverInterface  $connections  The database read. Its default connection is asked at each call.
     * @param  LedgerReader  $ledger  When each line was paid.
     * @param  MembershipStatuses  $statuses  Whether each membership lapsed or ended.
     * @param  MembershipDays  $days  Today, the moment now and the day of a moment.
     * @param  SettingsReader  $settings  How long a new member stays before a referral qualifies.
     * @param  TermLineDays  $lineDays  The days an open first term paid for.
     * @param  FirstTerms  $firstTerms  The day such a term started.
     * @param  MembershipPlans  $plans  The plan each membership is on.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private LedgerReader $ledger,
        private MembershipStatuses $statuses,
        private MembershipDays $days,
        private SettingsReader $settings,
        private TermLineDays $lineDays,
        private FirstTerms $firstTerms,
        private MembershipPlans $plans,
    ) {}

    /**
     * The source record a referral's reward names.
     *
     * @param  Referral  $referral  The referral.
     */
    public static function sourceRecordOf(Referral $referral): string
    {
        return self::SOURCE_PREFIX.$referral->public_id;
    }

    /**
     * Where each of some referrals stands now.
     *
     * @param  list<Referral>  $referrals  The referrals.
     * @return array<int, ReferralStatusView> By the referrals' row keys, every one given.
     */
    public function of(array $referrals): array
    {
        if ($referrals === []) {
            return [];
        }
        $rewards = $this->rewardsOf($referrals);
        $judged = $this->judged(array_values(array_filter($referrals, static fn (Referral $referral): bool => $referral->settlement === null)));
        $views = [];
        foreach ($referrals as $referral) {
            $reward = $rewards[self::sourceRecordOf($referral)] ?? null;
            if ($referral->settlement !== null) {
                $views[$referral->id] = $referral->settlement === ReferralSettlement::Rewarded
                    ? new ReferralStatusView(ReferralStatus::Rewarded, reward: $reward)
                    : new ReferralStatusView(ReferralStatus::NoReward, ReferralDetail::from($referral->settlement->value), reward: $reward);

                continue;
            }
            [$qualified, $detail, $qualifiesOn] = $judged[$referral->id];
            $views[$referral->id] = $detail === null
                ? new ReferralStatusView(ReferralStatus::Pending, qualifiesOn: $qualifiesOn, reward: $reward, qualified: $qualified)
                : new ReferralStatusView(ReferralStatus::NoReward, $detail, reward: $reward);
        }

        return $views;
    }

    /**
     * The reward each referral gave, by the source record it names, in two statements.
     *
     * @param  list<Referral>  $referrals  The referrals.
     * @return array<string, ReferralReward> By the source record; one with no reward is left out.
     *
     * @throws \LogicException When a grant's membership has no public id, which a saved membership never lacks.
     */
    private function rewardsOf(array $referrals): array
    {
        $records = array_map(self::sourceRecordOf(...), $referrals);
        $rewards = [];
        $grants = FreeMonthGrant::query()->join('memberships', 'memberships.id', '=', 'free_month_grants.membership_id')
            ->whereIn('free_month_grants.source_record', $records)
            ->get(['free_month_grants.public_id', 'free_month_grants.months', 'free_month_grants.source_record', 'memberships.public_id as membership_public_id']);
        foreach ($grants as $grant) {
            $membershipId = PublicId::fromText((string) $grant->getAttribute('membership_public_id'));
            if (! $membershipId instanceof PublicId) {
                throw new \LogicException('A grant\'s membership always has a public id.');
            }
            $rewards[(string) $grant->source_record] = new ReferralReward(ReferralRewardType::FreeMonths, $grant->months, null, $grant->publicId(), $membershipId, null);
        }
        foreach (Credit::query()->whereIn('source_record', $records)->get(['public_id', 'amount', 'currency', 'source_record']) as $credit) {
            $rewards[(string) $credit->source_record] = new ReferralReward(ReferralRewardType::Credit, null, new Money($credit->amount, $credit->currency), null, null, $credit->publicId());
        }

        return $rewards;
    }

    /**
     * How each referral not settled stands by its membership: whether it qualified, why it earned nothing
     * where it did, and the day it qualifies, in a fixed number of statements however many there are.
     *
     * @param  list<Referral>  $referrals  The referrals not settled.
     * @return array<int, array{0: bool, 1: ?ReferralDetail, 2: ?string}> By the referrals' row keys.
     */
    private function judged(array $referrals): array
    {
        if ($referrals === []) {
            return [];
        }
        $memberships = [];
        foreach (Membership::query()->whereKey(array_values(array_unique(array_map(static fn (Referral $referral): int => $referral->membership_id, $referrals))))->get() as $membership) {
            $memberships[$membership->id] = $membership;
        }
        $lines = $this->termLinesOf(array_values($memberships));
        $paidKeys = [];
        foreach ($lines as $ofMembership) {
            foreach ($ofMembership as $line) {
                if ($line['paid']) {
                    $paidKeys[] = $line['id'];
                }
            }
        }
        $paidAt = $this->ledger->settledAt($paidKeys);
        $now = $this->days->now();
        $today = $this->days->dayOf($now);
        $details = $memberships === [] ? [] : $this->statuses->getDetailsByMembership(array_values($memberships));
        $judged = [];
        foreach ($referrals as $referral) {
            $membership = $memberships[$referral->membership_id] ?? null;
            $ofMembership = $membership === null ? [] : ($lines[$membership->public_id] ?? []);
            $known = $membership === null ? null : ($details[$membership->id] ?? null)?->asOf($now);
            [$qualified, $qualifiesOn, $annual, $gap, $neverCharged] = $this->qualification($ofMembership, $paidAt, $now);
            $detail = null;
            if ($qualified && $annual && $qualifiesOn !== null) {
                // An annual referral earns nothing where its membership ended or lapsed before its day.
                $detail = match ($known?->getStatusOn($qualifiesOn, false)) {
                    MembershipStatus::Ended => ReferralDetail::Ended,
                    MembershipStatus::Lapsed => ReferralDetail::Lapsed,
                    default => null,
                };
                $qualified = $detail === null;
            }
            if (! $qualified && $detail === null) {
                $status = $known?->getStatusOn($today, false);
                $detail = match (true) {
                    array_filter($ofMembership, static fn (array $line): bool => $line['refunded']) !== [],
                    $annual && $ofMembership[0]['givenBack'] => ReferralDetail::Refunded,
                    $status === MembershipStatus::Ended => ReferralDetail::Ended,
                    $status === MembershipStatus::Lapsed, $gap => ReferralDetail::Lapsed,
                    default => null,
                };
            }
            // An annual first term that charged nothing is no payment, and nothing later can qualify it.
            if ($detail === null && $neverCharged) {
                $detail = ReferralDetail::NotCharged;
            }
            $judged[$referral->id] = [$qualified, $detail, $detail === null ? $qualifiesOn : null];
        }

        return $judged;
    }

    /**
     * Whether a referral qualified by its membership's term lines, and the day it qualifies: the day it did,
     * or, where it has not, the day it will if each coming term is paid when it falls due; whether it goes by
     * the annual rule; whether a gap broke its run, so that it never can; and whether its annual first term
     * charged nothing, so that it is no payment and the referral never qualifies: the annual rule reads that
     * line alone.
     *
     * @param  list<array{id: int, startsOn: string, endsOn: string, paid: bool, refunded: bool, nothingCharged: bool, givenBack: bool}>  $lines  The membership's term lines, the earliest first.
     * @param  array<int, ?\DateTimeImmutable>  $paidAt  When each paid line came to owe nothing, by row key.
     * @param  \DateTimeImmutable  $now  The moment now.
     * @return array{0: bool, 1: ?string, 2: bool, 3: bool, 4: bool} Whether it qualified, and the day, `Y-m-d`, null
     *                                                               where it is not known; whether by the annual rule;
     *                                                               whether a gap broke the run; whether the annual first term charged nothing.
     */
    private function qualification(array $lines, array $paidAt, \DateTimeImmutable $now): array
    {
        if ($lines === []) {
            return [false, null, false, false, false];
        }
        $today = $this->days->today();
        $first = $lines[0];
        if (self::monthsOf($first['startsOn'], $first['endsOn']) >= self::YEAR_MONTHS) {
            $days = $this->settings->integer(ReferralSettings::ANNUAL_DAYS);
            if ($first['nothingCharged']) {
                return [false, null, true, false, true];
            }
            // A payment stands unrefunded only while nothing of it went back by any route, the credit of a
            // change of plan included; a monthly run counts charged months, so a change inside it does not break it.
            $paid = $first['paid'] && ! $first['givenBack'] ? ($paidAt[$first['id']] ?? null) : null;
            if ($paid === null) {
                return [false, MembershipDetails::addDays($today, $days), true, false, false];
            }
            $qualifiesAt = \DateTimeImmutable::createFromInterface($paid)->modify("+{$days} days");

            return [$qualifiesAt <= $now, $this->days->dayOf($qualifiesAt), true, false, false];
        }
        $needed = $this->settings->integer(ReferralSettings::MONTHS_IN_ROW);
        $cursor = $first['startsOn'];
        $counted = 0;
        $lastPaid = null;
        foreach ($lines as $line) {
            if ($line['endsOn'] < $cursor) {
                continue;
            }
            if ($line['startsOn'] > $cursor) {
                return [false, null, false, true, false];
            }
            $next = MembershipDetails::addDays($line['endsOn'], 1);
            if ($line['nothingCharged']) {
                $cursor = $next;

                continue;
            }
            $at = $line['paid'] ? ($paidAt[$line['id']] ?? null) : null;
            if ($at === null) {
                break;
            }
            $counted += self::monthsOf($line['startsOn'], $line['endsOn']);
            $cursor = $next;
            $lastPaid = $lastPaid === null || $at > $lastPaid ? $at : $lastPaid;
            if ($counted >= $needed) {
                return [true, $this->days->dayOf($lastPaid), false, false, false];
            }
        }
        $coming = (new BillingDay($cursor))->monthsAfter($cursor, $needed - $counted - 1);

        return [false, max($coming, $today), false, false, false];
    }

    /**
     * The term lines of some memberships with what decides each, the earliest first, in one statement: a
     * line that gives back is left out, and so is one voided whole. A line is refunded where a refund was
     * recorded on it or a void took part of it, paid where it is paid in full and neither, charges
     * nothing where its price after what was taken off and waived is nothing, and given back where a later
     * line gave back part of it, as a change of plan does, which only the annual rule reads.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return array<string, list<array{id: int, startsOn: string, endsOn: string, paid: bool, refunded: bool, nothingCharged: bool, givenBack: bool}>> By the membership's public id.
     */
    private function termLinesOf(array $memberships): array
    {
        if ($memberships === []) {
            return [];
        }
        $database = $this->connections->connection();
        $ids = array_map(static fn (Membership $membership): string => $membership->public_id, $memberships);
        $keys = $database->table('invoice_lines')->where('type', InvoiceLineType::MembershipTerm->value)->whereIn('for_record', $ids)->whereNotNull('term_starts_on')->select('id');
        $rows = $database->table('invoice_lines as l')
            ->joinSub(FiguresQuery::lineFigures($database, $keys), 'f', 'f.id', '=', 'l.id')
            ->where('f.total', '>=', 0)
            ->where('f.void', 0)
            ->selectRaw('l.id, l.for_record, l.term_starts_on, l.term_ends_on, f.paid_in_full, f.refunded, f.voided, f.charged, f.credited')
            ->orderBy('l.term_starts_on')->orderBy('l.id')
            ->get();
        // A first term that waited for a program has no last day on its line: its days are the term it started,
        // read from its span, and while it waits it is one day long (MEM-24).
        $open = [];
        foreach ($rows as $row) {
            if ($row->term_ends_on === null) {
                $open[(int) $row->id] = ['forRecord' => (string) $row->for_record, 'startsOn' => (string) $row->term_starts_on];
            }
        }
        $openEnds = $this->lineDays->openEnds($open);
        $plans = [];
        if (array_filter($openEnds, static fn (?string $end): bool => $end !== null) !== []) {
            foreach ($this->plans->plansOn($memberships, $this->days->today()) as $membershipKey => $plan) {
                $plans[$membershipKey] = $plan;
            }
        }
        $byPublicId = [];
        foreach ($memberships as $membership) {
            $byPublicId[$membership->public_id] = $membership->id;
        }
        $lines = [];
        foreach ($rows as $row) {
            $refunded = (int) $row->refunded > 0 || (int) $row->voided > 0;
            $startsOn = (string) $row->term_starts_on;
            $endsOn = $row->term_ends_on === null ? null : (string) $row->term_ends_on;
            if ($endsOn === null) {
                $endsOn = $openEnds[(int) $row->id] ?? null;
                $plan = $plans[$byPublicId[(string) $row->for_record] ?? 0] ?? null;
                if ($endsOn !== null && $plan !== null) {
                    $startsOn = $this->firstTerms->startedOn($plan, $endsOn, $startsOn);
                }
                $endsOn ??= $startsOn;
            }
            $lines[(string) $row->for_record][] = [
                'id' => (int) $row->id,
                'startsOn' => $startsOn,
                'endsOn' => $endsOn,
                'paid' => (int) $row->paid_in_full === 1 && ! $refunded,
                'refunded' => $refunded,
                'nothingCharged' => (int) $row->charged <= 0 && (int) $row->voided === 0,
                'givenBack' => (int) $row->credited > 0,
            ];
        }

        return $lines;
    }

    /**
     * How many whole months a term from one day to another covers, at least one and at most a year, counted
     * as a billing day is.
     *
     * @param  string  $startsOn  Its first day, `Y-m-d`.
     * @param  string  $endsOn  Its last day, `Y-m-d`.
     */
    private static function monthsOf(string $startsOn, string $endsOn): int
    {
        $after = MembershipDetails::addDays($endsOn, 1);
        $day = new BillingDay($startsOn);
        $months = 0;
        while ($months < self::YEAR_MONTHS && $day->monthsAfter($startsOn, $months + 1) <= $after) {
            $months++;
        }

        return max(1, $months);
    }
}
