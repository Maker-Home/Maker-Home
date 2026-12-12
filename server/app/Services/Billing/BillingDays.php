<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\NamedLock;
use App\Contracts\People\PersonReferenceHolder;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\Memberships\PeriodSource;
use App\Models\Billing\AccountBillingDay;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Services\People\UnmergedPeople;
use App\Support\Audit\RecordGone;
use App\Support\Billing\BillingAccount;
use App\Support\Billing\BillingDay;
use App\Support\Billing\Term;
use App\Support\Memberships\MembershipDetails;
use App\Support\Memberships\PaidSpan;
use App\Support\People\PersonMerge;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * The billing day of each account, the one reader and writer of it (docs/design.md PAY-33, PAY-29, PAY-44,
 * D78, R186, R245; the plan's decision 29). An account is a household where a membership covers one, and
 * otherwise the person who pays. A household's day belongs to the household, so a change of who pays for
 * it moves no day. A day is asked by membership or by household, and the two cannot disagree: a person
 * may pay for several accounts, and a caller that wants the days a person is charged on asks for each
 * live membership they pay for.
 *
 * The account's day is its newest row, the one with the highest key, and every read and every guard goes
 * through {@see newestRow()}. Each row names the membership it was written for, and a membership stands on
 * the account's day only where a row of the account names it: one the system never billed, such as one
 * assigned without charge, holds no day. Whether a membership has ended is its own standing, its holder's
 * suspension left out ({@see MembershipStatuses::getOwnStatusesAt()}): good or in grace, it has not;
 * lapsed or ended, it has. A row is written:
 *
 * - by {@see begin()}, the one entry for a paid term here, which decides from what is stored whether the
 *   term starts the account's day or falls on the one it has: where another membership the account's rows
 *   name has not ended, the account keeps its day (PAY-33: the caller bills the part term into step);
 *   where the membership's own row stands and it had not ended on the eve of the term, its day stands;
 *   where it had ended, the member comes back and the day given begins a new day, after the last day the
 *   account's memberships were paid for (PAY-29); a membership moved from another account carries the day
 *   it was billed on there across (PAY-44); and otherwise the day given begins the account's day;
 * - by {@see takeOver()}, when a membership the import source billed is handed over here (MIG-14,
 *   MIG-17), from the mirror: the day after the import's last paid-through day, or the first day of that
 *   span where it gives the same billing day, so a member the source billed on the 31st is billed on the
 *   31st again from the next long month. Run again it changes nothing;
 * - by {@see moveTo()}, when a change of plan between monthly and yearly takes effect at once and its day
 *   becomes the account's billing day (PAY-44);
 * - by a merge of two people ({@see moveReferences()}), restating the day the kept account keeps.
 *
 * Where a write answers a membership the account's day that stands for another, it adds a row restating
 * that day and naming this membership, so a later call for it finds its own row and never moves the day,
 * and a move of it to another account carries the day across.
 *
 * For a membership the import source bills no row is read: its day is the mirror's, read through
 * {@see MembershipRepository::getPaidThrough()}, so it follows the latest correction of a span, and shadow billing
 * asks on the day the source would charge (MIG-15).
 *
 * Every write is made inside the transaction of the paid term or the change of biller it belongs to, and
 * throws outside one, so a day is never left behind by a term that was not recorded. Inside it, a write
 * holds the person whose account it is (a merged person's write throws {@see RecordGone}), reads the
 * membership again under a lock and decides the account from what is stored, then takes the account's
 * named lock, so a day begun twice at once is one row. A merge already holds both people's rows, so no
 * write of their accounts runs beside it.
 *
 * The code survives a pending migration: while the table, or its column naming the membership, is not
 * there, every account reads as having no day and a merge moves nothing.
 */
final readonly class BillingDays implements PersonReferenceHolder
{
    /** The start of each account's lock name; the rest is {@see lockName()}. */
    public const string LOCK = 'billing.day';

    /** The standings of a membership, its holder's suspension left out, that has not ended. */
    private const array NOT_ENDED = [MembershipStatus::Good, MembershipStatus::Grace];

    /** The standings of a membership, its holder's suspension left out, that has ended. */
    private const array ENDED = [MembershipStatus::Lapsed, MembershipStatus::Ended];

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every write runs in. Its default connection is asked at each call.
     * @param  NamedLock  $locks  The account's lock.
     * @param  MembershipRepository  $memberships  A span's paid-through day as read now.
     * @param  MembershipStatuses  $statuses  Whether a membership has ended, and its facts.
     * @param  UnmergedPeople  $people  The person whose account a write is, held.
     * @param  MembershipDays  $days  Today, in the organization's days.
     * @param  float  $lockWaitSeconds  How long a write waits for another write of the same account, in seconds.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private NamedLock $locks,
        private MembershipRepository $memberships,
        private MembershipStatuses $statuses,
        private UnmergedPeople $people,
        private MembershipDays $days,
        private float $lockWaitSeconds = 10.0,
    ) {}

    /**
     * The billing day of the account a membership is on: its household's where it covers one, its
     * payer's otherwise; for a membership the import source bills, the mirror's.
     *
     * @param  Membership  $membership  The membership.
     * @return ?BillingDay Null where none was begun, or the mirror holds no paid-through day.
     */
    public function forMembership(Membership $membership): ?BillingDay
    {
        return $this->daysOf([$membership])[0];
    }

    /**
     * The billing day of the account each of some memberships is on, as {@see forMembership()} answers
     * one, in a fixed number of statements: the newest row of each account, and the spans the import
     * recorded of each membership it bills, each read once for them all.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return array<int, ?BillingDay> By the memberships' row keys; null where none was begun, or the mirror holds no paid-through day.
     */
    public function forMemberships(array $memberships): array
    {
        $days = [];
        foreach ($this->daysOf($memberships) as $position => $day) {
            $days[$memberships[$position]->id] = $day;
        }

        return $days;
    }

    /**
     * The billing day of the account each of some memberships is on, in the order given, read as
     * {@see forMemberships()} reads them; a membership not yet saved is answered too.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return list<?BillingDay>
     */
    private function daysOf(array $memberships): array
    {
        $mirrored = array_values(array_filter($memberships, static fn (Membership $membership): bool => $membership->isInChargeElsewhere()));
        $periods = [];
        if ($mirrored !== []) {
            foreach (MembershipPeriod::query()->whereIn('membership_id', array_map(static fn (Membership $membership): int => $membership->id, $mirrored))->where('recorded_by', PeriodSource::Import)->orderBy('id')->get() as $period) {
                $periods[$period->membership_id][] = $period;
            }
        }
        $paidThrough = $periods === [] ? [] : $this->memberships->getPaidThroughByPeriod(array_merge(...array_values($periods)));
        $accounts = array_map(static fn (Membership $membership): BillingAccount => BillingAccount::of($membership), array_values(array_filter($memberships, static fn (Membership $membership): bool => ! $membership->isInChargeElsewhere())));
        $newest = $this->newestRows($accounts);
        $days = [];
        foreach ($memberships as $membership) {
            if ($membership->isInChargeElsewhere()) {
                $days[] = self::mirrorDay($periods[$membership->id] ?? [], $paidThrough);
            } else {
                $row = $newest[BillingAccount::of($membership)->column()][BillingAccount::of($membership)->id] ?? null;
                $days[] = $row === null ? null : new BillingDay($row->counted_from);
            }
        }

        return $days;
    }

    /**
     * The billing day of a household's account: the mirror's where the import source bills its newest
     * membership.
     *
     * @param  Household  $household  The household.
     * @return ?BillingDay Null where none was begun, or the mirror holds no paid-through day.
     */
    public function forHousehold(Household $household): ?BillingDay
    {
        $account = BillingAccount::household($household->id);
        $newest = Membership::query()->where('household_id', $household->id)->orderByDesc('id')->first();

        return $newest !== null && $newest->isInChargeElsewhere() ? $this->fromMirror($newest) : $this->dayOf($account);
    }

    /**
     * The billing day a paid term here is charged on, decided here and written where it is new, inside
     * that term's transaction, before anything in it locks the membership; the term may be recorded
     * before or after, since its own days are left out of what is decided: the membership's standing is
     * read on the eve of the term, and the last day paid for leaves out its spans that start on the term's
     * first day. In this order:
     *
     * - another membership the account's rows name has not ended: the account's day, restated by a row
     *   naming this membership where none does;
     * - the account has a day and no row of it names any membership: that day, restated for this one;
     * - no row of the account names this membership: the day it was billed on on another account where it
     *   was moved from one (PAY-44), and otherwise the day given;
     * - this membership had not ended on the eve of the term, or the account's day is the day given: the
     *   account's day, and nothing is written;
     * - it had ended: the member comes back (PAY-29), and the day given begins a new day.
     *
     * So a day begun twice is one row.
     *
     * @param  Membership  $membership  The membership whose paid term it is.
     * @param  ?string  $day  The term's first day, `Y-m-d`; today when null.
     * @return BillingDay|Refusal A refusal: `inChargeElsewhere` for a membership the import source bills,
     *                            whose day is the mirror's; `invalidArgument` naming `day` for a member who
     *                            comes back on or before the last day the account's memberships were
     *                            paid for; `unavailable` when another write of the account holds it past
     *                            the wait.
     *
     * @throws \LogicException When no transaction is open, or the day is not `Y-m-d`.
     * @throws RecordGone When the person who pays was merged into another.
     */
    public function begin(Membership $membership, ?string $day = null): BillingDay|Refusal
    {
        $this->inTransaction();
        $day = $this->dayOrToday($day);
        $stored = $this->held($membership, false);
        if ($stored->isInChargeElsewhere()) {
            return $this->inChargeElsewhere();
        }
        $account = BillingAccount::of($stored);
        if (! $this->lock($account)) {
            return $this->busy();
        }
        $newest = $this->newestRow($account);
        if ($newest === null) {
            return $this->write($account, $this->carriedDay($account, $stored) ?? $day, $stored->id);
        }
        $eve = $this->days->momentOf(Term::addDays($day, -1));
        $named = $this->namedOn($account);
        $isNamed = in_array($stored->id, $named, true);
        if ($this->anotherRunning($account, $stored, $named, $eve) || $named === []) {
            return $isNamed ? new BillingDay($newest->counted_from) : $this->write($account, $newest->counted_from, $stored->id);
        }
        if (! $isNamed) {
            return $this->write($account, $this->carriedDay($account, $stored) ?? $day, $stored->id);
        }
        if ($newest->counted_from === $day || ! in_array($this->statuses->getOwnStatusesAt([$stored], $eve)[$stored->id], self::ENDED, true)) {
            return new BillingDay($newest->counted_from);
        }
        $paid = $this->lastPaid($this->billedOn($account, $named), $stored, $day);
        if ($paid['open'] || ($paid['last'] !== null && $day <= $paid['last'])) {
            $through = $paid['open'] ? 'with no last day' : "through {$paid['last']}";

            return new Refusal(
                RefusalCode::InvalidArgument,
                "A member who comes back starts a new billing day after the last day paid for, and this account is paid for {$through}.",
                'The day a member comes back on is after the last paid day of the account\'s memberships.',
                ['day' => 'is not after the last day the account was paid for'],
            );
        }

        return $this->write($account, $day, $stored->id);
    }

    /**
     * Write the billing day of a membership handed over from the import source (MIG-14, MIG-17), inside
     * the step that changes the biller and before the biller changes, before anything in that
     * transaction locks the membership: it takes the membership's row for update itself, so a span the
     * import records meanwhile waits and is then refused. From the spans the import recorded, the day
     * after the last paid-through day, or that span's first day where it gives the same billing day
     * (R186). Run again, or after a term paid here, it answers the account's day. Where another
     * membership the account's rows name has not ended, or the account has that day already, it answers
     * the account's day, restated by a row naming this membership.
     *
     * @param  Membership  $membership  The membership handed over.
     * @return BillingDay|Refusal A refusal: `invalidArgument` naming `membership` where the import recorded no
     *                            paid span with a last day, so the source would charge on no day;
     *                            `unavailable` when another write of the account holds it past the wait.
     *
     * @throws \LogicException When no transaction is open.
     * @throws RecordGone When the person who pays was merged into another.
     */
    public function takeOver(Membership $membership): BillingDay|Refusal
    {
        $this->inTransaction();
        $stored = $this->held($membership, true);
        $mirrored = $this->fromMirror($stored);
        if ($mirrored === null) {
            return new Refusal(
                RefusalCode::InvalidArgument,
                'This membership has no paid-through day to count a billing day from.',
                'A membership handed over from the import source has a paid span with a last day, and the billing day is the day after it.',
                ['membership' => 'has no paid span with a last day'],
            );
        }
        $account = BillingAccount::of($stored);
        if (! $this->lock($account)) {
            return $this->busy();
        }
        [$day, $writes] = self::takenOverDay(
            $mirrored,
            $this->newestRow($account)?->counted_from,
            fn (): bool => $this->handedOverAlready($account, $stored),
            fn (): bool => $this->anotherRunning($account, $stored, $this->namedOn($account), $this->days->now()),
        );

        return $writes ? $this->write($account, $day, $stored->id) : new BillingDay($day);
    }

    /**
     * The billing day {@see takeOver()} would write, or answer, for each of some memberships were each
     * handed over now, by the membership's row key: decided by the same rule from the same facts, read
     * without a lock, outside any transaction of its own, and writing nothing. A membership whose import
     * recorded no paid span with a last day answers null, where the hand-over is refused. It reads in a
     * fixed number of statements however many memberships there are, twelve in all: one each for whether
     * the table is there, the spans the import recorded, their corrections, the accounts' rows and the
     * memberships on those accounts, and the seven of one read of the other memberships' standings
     * ({@see MembershipStatuses::getOwnStatusesAt()}), left out where no other is named; none for an
     * empty list.
     *
     * @param  list<Membership>  $memberships  The memberships, as stored.
     * @return array<int, ?BillingDay>
     */
    public function takeOverDays(array $memberships): array
    {
        if ($memberships === []) {
            return [];
        }
        $present = $this->present();
        $periods = [];
        foreach (MembershipPeriod::query()->whereIn('membership_id', array_map(static fn (Membership $membership): int => $membership->id, $memberships))
            ->where('recorded_by', PeriodSource::Import)->orderBy('id')->get() as $period) {
            $periods[$period->membership_id][] = $period;
        }
        $paidThrough = $this->memberships->getPaidThroughByPeriod(array_merge([], ...array_values($periods)));
        $accounts = [];
        foreach ($memberships as $membership) {
            $accounts[$membership->id] = BillingAccount::of($membership);
        }
        $rows = $present ? $this->rowsOf(array_values($accounts)) : [];
        $onAccounts = $this->membershipsOnEach(array_values($accounts));
        $others = [];
        foreach ($memberships as $membership) {
            $key = self::accountKey($accounts[$membership->id]);
            $others[$membership->id] = self::otherBilledOn($onAccounts[$key] ?? [], $membership, self::namedIn($rows[$key] ?? []));
        }
        $everyOther = [];
        foreach ($others as $list) {
            foreach ($list as $other) {
                $everyOther[$other->id] = $other;
            }
        }
        $statuses = $everyOther === [] ? [] : $this->statuses->getOwnStatusesAt(array_values($everyOther), $this->days->now());
        $days = [];
        foreach ($memberships as $membership) {
            $mirrored = self::mirrorDay($periods[$membership->id] ?? [], $paidThrough);
            if ($mirrored === null) {
                $days[$membership->id] = null;

                continue;
            }
            $accountRows = $rows[self::accountKey($accounts[$membership->id])] ?? [];
            $newest = $accountRows === [] ? null : $accountRows[count($accountRows) - 1];
            [$day] = self::takenOverDay(
                $mirrored,
                $newest?->counted_from,
                fn (): bool => $this->handedOverIn($accountRows, $membership),
                static fn (): bool => self::runningAmong($others[$membership->id], $statuses),
            );
            $days[$membership->id] = new BillingDay($day);
        }

        return $days;
    }

    /**
     * The one rule of the billing day of a membership handed over from the import source, which
     * {@see takeOver()} writes by and {@see takeOverDays()} reads by: with no row on the account, the
     * mirror's day begins it; handed over already, the account's day stands and nothing is written; where
     * the account is on the mirror's day already, or another membership its rows name runs here, the
     * account's day, restated for this membership; and otherwise the mirror's day. Each fact is asked only
     * where the rule reaches it.
     *
     * @param  BillingDay  $mirrored  The day after the import's last paid-through day.
     * @param  ?string  $newest  The day of the account's newest row, `Y-m-d`; null where it has none.
     * @param  \Closure(): bool  $handedOver  Whether the account has a row for it since its present biller took charge of it.
     * @param  \Closure(): bool  $anotherRunning  Whether another membership the account's rows name is billed here and has not ended.
     * @return array{0: string, 1: bool} The day, `Y-m-d`, and whether a row is written for it.
     */
    private static function takenOverDay(BillingDay $mirrored, ?string $newest, \Closure $handedOver, \Closure $anotherRunning): array
    {
        if ($newest === null) {
            return [$mirrored->countedFrom, true];
        }
        if ($handedOver()) {
            return [$newest, false];
        }
        if ($newest === $mirrored->countedFrom || $anotherRunning()) {
            return [$newest, true];
        }

        return [$mirrored->countedFrom, true];
    }

    /**
     * Move the billing day of a membership's account to the day a change of plan between monthly and
     * yearly takes effect, inside the transaction that applies the change (PAY-44): the new term starts
     * that day, and that day becomes the account's billing day, by a row naming this membership. Where the
     * account's day is that day already and its newest row names this membership, nothing is written, so
     * the same change applied twice is one row.
     *
     * @param  Membership  $membership  The membership whose plan changes.
     * @param  string  $day  The day the new term starts, `Y-m-d`.
     * @return BillingDay|Refusal A refusal: `inChargeElsewhere` for a membership the import source bills,
     *                            whose day is the mirror's; `unavailable` when another write of the account
     *                            holds it past the wait.
     *
     * @throws \LogicException When no transaction is open, or the day is not `Y-m-d`.
     * @throws RecordGone When the person who pays was merged into another.
     */
    public function moveTo(Membership $membership, string $day): BillingDay|Refusal
    {
        $this->inTransaction();
        $day = $this->dayOrToday($day);
        $stored = $this->held($membership, false);
        if ($stored->isInChargeElsewhere()) {
            return $this->inChargeElsewhere();
        }
        $account = BillingAccount::of($stored);
        if (! $this->lock($account)) {
            return $this->busy();
        }
        $newest = $this->newestRow($account);
        if ($newest !== null && $newest->counted_from === $day && $newest->membership_id === $stored->id) {
            return new BillingDay($day);
        }

        return $this->write($account, $day, $stored->id);
    }

    /**
     * A merge of two people who each pay for a membership that a row of their account names and that
     * has not ended, on accounts charged on different days of the month, is refused: an admin first ends
     * the membership made by mistake, as two people in different households are first taken out of one.
     * Two days counted from different months on the same day of the month are one billing day.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function checkMerge(PersonMerge $merge): ?Refusal
    {
        if (! $this->present()) {
            return null;
        }
        $from = $this->sideOf($merge->from, $merge);
        $to = $this->sideOf($merge->to, $merge);
        if ($from['running'] !== null && $to['running'] !== null && $from['day'] !== null && $to['day'] !== null
            && (new BillingDay($from['day']))->dayOfMonth !== (new BillingDay($to['day']))->dayOfMonth) {
            return new Refusal(
                RefusalCode::BillingDayConflict,
                'Both records pay for a running membership, each on its own billing day. End the one created by mistake, then merge.',
                'Each record pays for a membership billed here that has not ended, on a different billing day, and a merge never chooses between them (PAY-33, MEM-14).',
            );
        }

        return null;
    }

    /**
     * Move every billing day of the person merged to the person kept, each row through its audit path,
     * and where both had a day, restate the one the kept account keeps by a new row, whatever order the
     * rows were written in: the day of the one of them that pays for a membership their rows name that
     * has not ended; where neither does, the day of the one whose membership was paid for last. Runs
     * before the memberships part moves the people's memberships, its service provider being earlier by
     * name.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        if (! $this->present()) {
            return;
        }
        $from = $this->sideOf($merge->from, $merge);
        $to = $this->sideOf($merge->to, $merge);
        foreach (AccountBillingDay::query()->where('person_id', $merge->from->id)->orderBy('id')->get() as $row) {
            $row->person_id = $merge->to->id;
            $row->save();
        }
        if ($from['day'] === null || $to['day'] === null) {
            return;
        }
        $kept = match (true) {
            $from['running'] !== null && $to['running'] === null => $from,
            $to['running'] !== null => $to,
            $from['paid']['open'] && ! $to['paid']['open'] => $from,
            $to['paid']['open'] => $to,
            $from['paid']['last'] !== null && ($to['paid']['last'] === null || $from['paid']['last'] > $to['paid']['last']) => $from,
            default => $to,
        };
        $membership = $kept['running'] ?? $kept['paid']['membership'];
        $this->write(BillingAccount::person($merge->to->id), $kept['day'], $membership !== null ? $membership->id : $kept['dayFor']);
    }

    /**
     * Name the membership of each row written before rows named one, where its account has exactly one
     * membership billed here or handed over that it could be; a row of an account with several, or
     * none, is left as it is. For the migration that names them, run as the system's doing.
     *
     * @return int How many rows were named.
     */
    public function nameEarlierRows(): int
    {
        if (! $this->present()) {
            return 0;
        }
        $named = 0;
        foreach (AccountBillingDay::query()->whereNull('membership_id')->orderBy('id')->get() as $row) {
            $account = $row->household_id !== null ? BillingAccount::household($row->household_id) : BillingAccount::person((int) $row->person_id);
            $candidates = array_values(array_filter($this->membershipsOn($account), static fn (Membership $membership): bool => ! $membership->isInChargeElsewhere()));
            if (count($candidates) === 1) {
                $row->membership_id = $candidates[0]->id;
                $row->save();
                $named++;
            }
        }

        return $named;
    }

    /**
     * The lock name of an account's billing day.
     *
     * @param  BillingAccount  $account  The account.
     */
    public static function lockName(BillingAccount $account): string
    {
        return self::LOCK.':'.$account->column().':'.$account->id;
    }

    /**
     * What one side of a merge brings to the kept account: its day and the membership its newest row
     * names, a membership its rows name that is billed here and has not ended now, and the last day those
     * memberships were paid for. A membership is on the side's account when it covers no household and a
     * row of the side names it, and its payer is the person or, since the memberships part may have moved
     * it, the other of the two.
     *
     * @param  Person  $person  The person of that side.
     * @param  PersonMerge  $merge  The merge.
     * @return array{day: ?string, dayFor: ?int, running: ?Membership, paid: array{open: bool, last: ?string, membership: ?Membership}}
     */
    private function sideOf(Person $person, PersonMerge $merge): array
    {
        $account = BillingAccount::person($person->id);
        $named = $this->namedOn($account);
        $memberships = $named === [] ? [] : array_values(Membership::query()->whereNull('household_id')->whereKey($named)
            ->whereIn('payer_person_id', [$merge->from->id, $merge->to->id])
            ->where('billed_by', MembershipBiller::Here)->orderBy('id')->get()->all());
        $running = null;
        foreach ($this->statuses->getOwnStatusesAt($memberships, $this->days->now()) as $id => $standing) {
            if (in_array($standing, self::NOT_ENDED, true)) {
                foreach ($memberships as $membership) {
                    if ($membership->id === $id) {
                        $running = $membership;
                    }
                }
            }
        }
        $newest = $this->newestRow($account);

        return ['day' => $newest?->counted_from, 'dayFor' => $newest?->membership_id, 'running' => $running, 'paid' => $this->lastPaid($memberships, null, null)];
    }

    /**
     * The day after the mirror's last paid-through day of a membership, from the spans the import
     * recorded, each read by its latest correction: counted from that span's first day where that gives
     * the same billing day, so a day the source counted from the 31st and paid through a short month's
     * end stays the 31st; null where the import recorded no span, or a span with no last day.
     *
     * @param  Membership  $membership  The membership.
     */
    private function fromMirror(Membership $membership): ?BillingDay
    {
        $periods = array_values(MembershipPeriod::query()->where('membership_id', $membership->id)->where('recorded_by', PeriodSource::Import)->orderBy('id')->get()->all());

        return self::mirrorDay($periods, $this->memberships->getPaidThroughByPeriod($periods));
    }

    /**
     * The day after the last paid-through day of some spans the import recorded for one membership, in
     * row order, counted from that span's first day where that gives the same billing day; null where
     * there is none, or one has no last day.
     *
     * @param  list<MembershipPeriod>  $periods  The spans, in row order.
     * @param  array<int, ?string>  $paidThrough  Each span's last paid day as read now, by its row key.
     */
    private static function mirrorDay(array $periods, array $paidThrough): ?BillingDay
    {
        $latest = null;
        $latestThrough = null;
        foreach ($periods as $period) {
            $through = $paidThrough[$period->id] ?? null;
            if ($through === null) {
                return null;
            }
            if ($latestThrough === null || $through >= $latestThrough) {
                [$latest, $latestThrough] = [$period, $through];
            }
        }
        if ($latest === null) {
            return null;
        }
        $next = Term::addDays($latestThrough, 1);
        $fromSpan = new BillingDay($latest->starts_on);

        return $fromSpan->isOn($next) ? $fromSpan : new BillingDay($next);
    }

    /**
     * An account's day, or null; null for every account while the table is not there.
     *
     * @param  BillingAccount  $account  The account.
     */
    private function dayOf(BillingAccount $account): ?BillingDay
    {
        $newest = $this->present() ? $this->newestRow($account) : null;

        return $newest === null ? null : new BillingDay($newest->counted_from);
    }

    /**
     * The newest row of each of some accounts, as {@see newestRow()} reads one, in a statement for the
     * people's accounts and one for the households'; none for any while the table is not there.
     *
     * @param  list<BillingAccount>  $accounts  The accounts.
     * @return array<string, array<int, AccountBillingDay>> By the column that names the account, then the account's row key; an account with no row is left out.
     */
    private function newestRows(array $accounts): array
    {
        if ($accounts === [] || ! $this->present()) {
            return [];
        }
        $keys = [];
        foreach ($accounts as $account) {
            $keys[$account->column()][$account->id] = $account->id;
        }
        $newest = [];
        foreach ($keys as $column => $ids) {
            foreach (AccountBillingDay::query()->whereIn($column, array_values($ids))->orderByDesc('id')->get() as $row) {
                $id = (int) $row->getAttribute($column);
                $newest[$column][$id] ??= $row;
            }
        }

        return $newest;
    }

    /**
     * An account's newest row, the one with the highest key, which is its day; null where it has none.
     *
     * @param  BillingAccount  $account  The account.
     */
    private function newestRow(BillingAccount $account): ?AccountBillingDay
    {
        return AccountBillingDay::query()->where($account->column(), $account->id)->orderByDesc('id')->first();
    }

    /**
     * The row keys of the memberships the account's rows name.
     *
     * @param  BillingAccount  $account  The account.
     * @return list<int>
     */
    private function namedOn(BillingAccount $account): array
    {
        /** @var list<int> $named */
        $named = array_values(array_unique(array_map('intval', AccountBillingDay::query()->where($account->column(), $account->id)->whereNotNull('membership_id')->pluck('membership_id')->all())));

        return $named;
    }

    /**
     * Whether the account has a row for a membership written since its present biller took charge of it,
     * which a hand-over run again answers.
     *
     * @param  BillingAccount  $account  The account.
     * @param  Membership  $membership  The membership, as stored.
     */
    private function handedOverAlready(BillingAccount $account, Membership $membership): bool
    {
        return $this->handedOverIn(array_values(AccountBillingDay::query()->where($account->column(), $account->id)->where('membership_id', $membership->id)->get()->all()), $membership);
    }

    /**
     * Whether some rows of an account hold one for a membership written since its present biller took
     * charge of it.
     *
     * @param  list<AccountBillingDay>  $rows  The rows.
     * @param  Membership  $membership  The membership, as stored.
     */
    private function handedOverIn(array $rows, Membership $membership): bool
    {
        foreach ($rows as $row) {
            if ($row->membership_id === $membership->id && $this->days->dayOf($row->created_at) >= $membership->biller_since) {
                return true;
            }
        }

        return false;
    }

    /**
     * The rows of some accounts, each account's in row order, by {@see accountKey()}, in one statement.
     *
     * @param  list<BillingAccount>  $accounts  The accounts.
     * @return array<string, list<AccountBillingDay>>
     */
    private function rowsOf(array $accounts): array
    {
        [$people, $households] = self::keysOf($accounts);
        $rows = [];
        foreach (AccountBillingDay::query()->where(static fn (Builder $either): Builder => $either->whereIn('person_id', $people)->orWhereIn('household_id', $households))->orderBy('id')->get() as $row) {
            $rows[self::accountKey($row->household_id !== null ? BillingAccount::household($row->household_id) : BillingAccount::person((int) $row->person_id))][] = $row;
        }

        return $rows;
    }

    /**
     * The memberships on each of some accounts, as {@see membershipsOn()} answers them, by
     * {@see accountKey()}, in one statement.
     *
     * @param  list<BillingAccount>  $accounts  The accounts.
     * @return array<string, list<Membership>>
     */
    private function membershipsOnEach(array $accounts): array
    {
        [$people, $households] = self::keysOf($accounts);
        $on = [];
        foreach (Membership::query()->where(static fn (Builder $either): Builder => $either
            ->where(static fn (Builder $own): Builder => $own->whereNull('household_id')->whereIn('payer_person_id', $people))
            ->orWhereIn('household_id', $households))->orderBy('id')->get() as $membership) {
            $on[self::accountKey(BillingAccount::of($membership))][] = $membership;
        }

        return $on;
    }

    /**
     * The people's and the households' row keys of some accounts.
     *
     * @param  list<BillingAccount>  $accounts  The accounts.
     * @return array{0: list<int>, 1: list<int>}
     */
    private static function keysOf(array $accounts): array
    {
        $people = [];
        $households = [];
        foreach ($accounts as $account) {
            if ($account->household) {
                $households[$account->id] = $account->id;
            } else {
                $people[$account->id] = $account->id;
            }
        }

        return [array_values($people), array_values($households)];
    }

    /**
     * An account's key among others: its column and its row key.
     *
     * @param  BillingAccount  $account  The account.
     */
    private static function accountKey(BillingAccount $account): string
    {
        return $account->column().':'.$account->id;
    }

    /**
     * The row keys of the memberships some rows of an account name.
     *
     * @param  list<AccountBillingDay>  $rows  The rows.
     * @return list<int>
     */
    private static function namedIn(array $rows): array
    {
        $named = [];
        foreach ($rows as $row) {
            if ($row->membership_id !== null) {
                $named[(int) $row->membership_id] = (int) $row->membership_id;
            }
        }

        return array_values($named);
    }

    /**
     * The day of the account a membership was billed on before it came to this one: the newest other
     * account with a row that names it. Null where it has none.
     *
     * @param  BillingAccount  $account  The account it is on now.
     * @param  Membership  $membership  The membership.
     */
    private function carriedDay(BillingAccount $account, Membership $membership): ?string
    {
        $before = AccountBillingDay::query()->where('membership_id', $membership->id)
            ->where(static fn (Builder $query): Builder => $query->where($account->column(), '!=', $account->id)->orWhereNull($account->column()))
            ->orderByDesc('id')->first();
        if ($before === null) {
            return null;
        }
        $there = $before->household_id !== null ? BillingAccount::household($before->household_id) : BillingAccount::person((int) $before->person_id);

        return $this->newestRow($there)?->counted_from;
    }

    /**
     * Whether another membership on the account that its rows name is billed here and had not ended at a
     * moment, so the account's day stands for it.
     *
     * @param  BillingAccount  $account  The account.
     * @param  Membership  $membership  The membership the write is for.
     * @param  list<int>  $named  The memberships the account's rows name.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    private function anotherRunning(BillingAccount $account, Membership $membership, array $named, \DateTimeImmutable $at): bool
    {
        $others = self::otherBilledOn($this->membershipsOn($account), $membership, $named);

        return self::runningAmong($others, $this->statuses->getOwnStatusesAt($others, $at));
    }

    /**
     * Of the memberships on an account, those but one that its rows name and that are billed here.
     *
     * @param  list<Membership>  $onAccount  The memberships on the account.
     * @param  Membership  $membership  The one left out.
     * @param  list<int>  $named  The memberships the account's rows name.
     * @return list<Membership>
     */
    private static function otherBilledOn(array $onAccount, Membership $membership, array $named): array
    {
        return array_values(array_filter(self::billedAmong($onAccount, $named), static fn (Membership $other): bool => $other->id !== $membership->id));
    }

    /**
     * Whether one of some memberships has not ended, by their standings.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @param  array<int, MembershipStatus>  $statuses  Their own standings at the moment asked, by row key.
     */
    private static function runningAmong(array $memberships, array $statuses): bool
    {
        foreach ($memberships as $membership) {
            if (in_array($statuses[$membership->id] ?? null, self::NOT_ENDED, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The memberships on an account that its rows name and that are billed here.
     *
     * @param  BillingAccount  $account  The account.
     * @param  list<int>  $named  The memberships the account's rows name.
     * @return list<Membership>
     */
    private function billedOn(BillingAccount $account, array $named): array
    {
        return self::billedAmong($this->membershipsOn($account), $named);
    }

    /**
     * Of some memberships on an account, those its rows name and that are billed here.
     *
     * @param  list<Membership>  $onAccount  The memberships on the account.
     * @param  list<int>  $named  The memberships the account's rows name.
     * @return list<Membership>
     */
    private static function billedAmong(array $onAccount, array $named): array
    {
        return array_values(array_filter($onAccount, static fn (Membership $membership): bool => $membership->billed_by === MembershipBiller::Here && in_array($membership->id, $named, true)));
    }

    /**
     * The memberships on an account: of a household, those that cover it; of a person, those they pay for
     * that cover no household.
     *
     * @param  BillingAccount  $account  The account.
     * @return list<Membership>
     */
    private function membershipsOn(BillingAccount $account): array
    {
        $query = Membership::query();
        $query = $account->household ? $query->where('household_id', $account->id) : $query->where('payer_person_id', $account->id)->whereNull('household_id');

        return array_values($query->orderBy('id')->get()->all());
    }

    /**
     * The last day some memberships were paid for, each the memberships part's one answer
     * ({@see MembershipDetails::paidThrough()}, which stops at a membership's end), and the membership of
     * that day. The spans of one membership that start on a day are left out where both are given: a
     * term being begun is not a day paid for before it.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @param  ?Membership  $leaveOutOf  The membership whose spans from the day are left out; null for none.
     * @param  ?string  $fromDay  The first day of those spans, `Y-m-d`; null for none.
     * @return array{open: bool, last: ?string, membership: ?Membership} `open` where one is paid for with
     *                                                                   no last day, so it is paid for still.
     */
    private function lastPaid(array $memberships, ?Membership $leaveOutOf, ?string $fromDay): array
    {
        $answer = ['open' => false, 'last' => null, 'membership' => null];
        $details = $this->statuses->getDetailsByMembership($memberships);
        foreach ($memberships as $membership) {
            $own = $details[$membership->id];
            if ($leaveOutOf !== null && $fromDay !== null && $membership->id === $leaveOutOf->id) {
                $own = new MembershipDetails(array_values(array_filter($own->spans, static fn (PaidSpan $span): bool => $span->startsOn !== $fromDay)), $own->grace, $own->endsOn, $own->canceledOn, $own->extensions);
            }
            if ($own->spans === []) {
                continue;
            }
            $paidThrough = $own->paidThrough();
            if ($paidThrough === null) {
                return ['open' => true, 'last' => null, 'membership' => $membership];
            }
            if ($answer['last'] === null || $paidThrough > $answer['last']) {
                $answer = ['open' => false, 'last' => $paidThrough, 'membership' => $membership];
            }
        }

        return $answer;
    }

    /**
     * Hold the person whose account a write is, where it is a person's, then read the membership again
     * under a lock, so the account and the biller are decided from what is stored and a merge that
     * committed meanwhile is seen. The person is held before the membership, the order a merge takes.
     *
     * @param  Membership  $membership  The membership as the caller has it.
     * @param  bool  $forUpdate  Whether the membership's row is taken for update; under a shared lock otherwise.
     *
     * @throws RecordGone When the membership is not stored, or the person who pays was merged.
     */
    private function held(Membership $membership, bool $forUpdate): Membership
    {
        $stored = Membership::query()->whereKey($membership->id)->first() ?? throw new RecordGone('The membership is not stored.');
        if ($stored->household_id === null) {
            $this->people->hold(Person::query()->whereKey($stored->payer_person_id)->first() ?? throw new RecordGone('The person who pays is not stored.'));
        }
        $query = Membership::query()->whereKey($membership->id);

        return ($forUpdate ? $query->lockForUpdate() : $query->sharedLock())->first() ?? throw new RecordGone('The membership is not stored.');
    }

    /**
     * Write a row for an account.
     *
     * @param  BillingAccount  $account  The account.
     * @param  string  $day  The day it is counted from, `Y-m-d`.
     * @param  ?int  $membershipId  The row key of the membership it is written for; null where no
     *                              membership of a merged account is known.
     */
    private function write(BillingAccount $account, string $day, ?int $membershipId): BillingDay
    {
        $row = new AccountBillingDay([
            'person_id' => $account->household ? null : $account->id,
            'household_id' => $account->household ? $account->id : null,
            'membership_id' => $membershipId,
            'counted_from' => $day,
        ]);
        $row->save();

        return new BillingDay($day);
    }

    /**
     * Take an account's lock until the transaction ends.
     *
     * @param  BillingAccount  $account  The account.
     * @return bool Whether it was taken.
     */
    private function lock(BillingAccount $account): bool
    {
        return $this->locks->acquireForTransaction(self::lockName($account), $this->lockWaitSeconds);
    }

    /**
     * Refuse a write outside a transaction: a day is written with the paid term or the change of biller
     * it belongs to, and a day begun alone would stay when that is not recorded.
     *
     * @throws \LogicException When no transaction is open.
     */
    private function inTransaction(): void
    {
        if ($this->connections->connection()->transactionLevel() < 1) {
            throw new \LogicException('A billing day is written inside the transaction of the paid term or the change of biller it belongs to.');
        }
    }

    /**
     * The day given, checked, or today.
     *
     * @param  ?string  $day  The day, `Y-m-d`, or null.
     *
     * @throws \LogicException When the day is not `Y-m-d`.
     */
    private function dayOrToday(?string $day): string
    {
        if ($day === null) {
            return $this->days->today();
        }
        BillingDay::parts($day);

        return $day;
    }

    /**
     * Whether the table and its column naming the membership are there to be read, so the code survives
     * their pending migrations.
     */
    private function present(): bool
    {
        $row = $this->connections->connection()->selectOne("select exists (select 1 from information_schema.columns where table_schema = current_schema() and table_name = 'billing_days' and column_name = 'membership_id') as present");

        return is_object($row) && ($row->present ?? false) === true;
    }

    /**
     * The refusal for a membership the import source bills.
     */
    private function inChargeElsewhere(): Refusal
    {
        return new Refusal(RefusalCode::InChargeElsewhere, 'The system being left still bills this membership, so its billing day is read from there.', 'No billing day is kept for a membership the import source bills: it is the day after the mirror\'s paid-through day (MIG-15).');
    }

    /**
     * The refusal for an account another write holds past the wait.
     */
    private function busy(): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, 'Another change of this billing day is still being made. Try again shortly.', 'Another write of the account\'s billing day held it past the wait.');
    }
}
