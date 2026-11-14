<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Contracts\Memberships\Memberships;
use App\Contracts\Memberships\MembershipStandings;
use App\Contracts\NamedLock;
use App\Contracts\People\PersonReferenceHolder;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\PeriodSource;
use App\Enums\Memberships\Standing;
use App\Models\Billing\AccountBillingDay;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Services\People\StandingPeople;
use App\Support\Audit\RecordGone;
use App\Support\Billing\BillingAccount;
use App\Support\Billing\BillingDay;
use App\Support\Billing\Term;
use App\Support\People\PersonMerge;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;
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
 * through {@see newestRow()}. Each row names the membership it was written for. A row is written:
 *
 * - by {@see begin()}, at a membership's first paid term here, from the day given: unless the membership
 *   has a row on the account already, or another membership billed here that has not ended stands on the
 *   account's day, which it then answers (PAY-33: the caller bills the part term into step). A membership
 *   moved from another account carries the day it was billed on there across (PAY-44). Where the account
 *   has a day only from memberships that have ended, the day given begins a new one (PAY-29);
 * - by {@see beginAgain()}, when a member comes back after their membership ended (PAY-29): from the day
 *   they come back, which is after the last day the account's memberships were paid for;
 * - by {@see takeOver()}, when a membership the import source billed is handed over here (MIG-14,
 *   MIG-17), from the mirror: the day after the import's last paid-through day, or the first day of that
 *   span where it gives the same billing day, so a member the source billed on the 31st is billed on the
 *   31st again from the next long month. Run again it changes nothing;
 * - by a merge of two people ({@see moveReferences()}), restating the day the kept account keeps.
 *
 * For a membership the import source bills no row is read: its day is the mirror's, read through
 * {@see Memberships::paidThrough()}, so it follows the latest correction of a span, and shadow billing
 * asks on the day the source would charge (MIG-15).
 *
 * Every write is made inside the transaction of the paid term or the change of biller it belongs to, and
 * throws outside one, so a day is never left behind by a term that was not recorded. Inside it, a write
 * holds the person whose account it is (a merged person's write throws {@see RecordGone}), reads the
 * membership again under a shared lock and decides the account from what is stored, then takes the
 * account's named lock, so a day begun twice at once is one row. A merge already holds both people's rows,
 * so no write of their accounts runs beside it. Reads of a membership are a moment's: "has not ended" is
 * its standing now, good, grace, paused or suspended.
 *
 * The code survives a pending migration: while the table, or its column naming the membership, is not
 * there, every account reads as having no day and a merge moves nothing.
 */
final readonly class BillingDays implements PersonReferenceHolder
{
    /** The start of each account's lock name; the rest is {@see lockName()}. */
    public const string LOCK = 'billing.day';

    /** The standings of a membership that has not ended. */
    private const array RUNNING = [Standing::Good, Standing::Grace, Standing::Paused, Standing::Suspended];

    /**
     * @param  ConnectionInterface  $database  The transaction every write runs in.
     * @param  NamedLock  $locks  The account's lock.
     * @param  Memberships  $memberships  A span's paid-through day as read now.
     * @param  MembershipStandings  $standings  Whether a membership has ended.
     * @param  StandingPeople  $people  The person whose account a write is, held.
     * @param  MembershipDays  $days  Today, in the organization's days.
     * @param  float  $lockWaitSeconds  How long a write waits for another write of the same account, in seconds.
     */
    public function __construct(
        private ConnectionInterface $database,
        private NamedLock $locks,
        private Memberships $memberships,
        private MembershipStandings $standings,
        private StandingPeople $people,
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
        return $membership->isInChargeElsewhere() ? $this->fromMirror($membership) : $this->dayOf(BillingAccount::of($membership));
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
     * Begin the billing day of a membership's account at its first paid term here, inside that term's
     * transaction: counted from the day given, unless the account's day stands already for this
     * membership or for another that has not ended, which is then answered and nothing is written. A
     * membership with a row on another account carries that account's day across (PAY-44). So a day
     * begun twice is one row.
     *
     * @param  Membership  $membership  The membership whose first paid term it is.
     * @param  ?string  $day  The term's first day, `Y-m-d`; today when null.
     * @return BillingDay|Refusal A refusal with code `inChargeElsewhere` for a membership the import
     *                            source bills, whose day is the mirror's; `unavailable` when another
     *                            write of the account holds it past the wait.
     *
     * @throws \LogicException When no transaction is open, or the day is not `Y-m-d`.
     * @throws RecordGone When the person who pays was merged into another.
     */
    public function begin(Membership $membership, ?string $day = null): BillingDay|Refusal
    {
        $this->inTransaction();
        $day = $this->dayOrToday($day);
        $stored = $this->held($membership);
        if ($stored->isInChargeElsewhere()) {
            return $this->inChargeElsewhere();
        }
        $account = BillingAccount::of($stored);
        if (! $this->lock($account)) {
            return $this->busy();
        }
        $newest = $this->newestRow($account);
        if ($newest !== null && ($this->namesOnAccount($account, $stored) || $this->anotherRunning($account, $stored))) {
            return new BillingDay($newest->counted_from);
        }

        return $this->write($account, $this->carriedDay($account, $stored) ?? $day, $stored);
    }

    /**
     * Begin a new billing day for a member who comes back after their membership ended (PAY-29), inside
     * the transaction of the term they come back on: their new term starts that day, and that day
     * becomes their billing day. Asked again for the day the account has, it changes nothing. Where
     * another membership billed here on the account has not ended, the account keeps its day, which is
     * answered.
     *
     * @param  Membership  $membership  The membership the member comes back on.
     * @param  ?string  $day  The new term's first day, `Y-m-d`; today when null.
     * @return BillingDay|Refusal A refusal: `inChargeElsewhere` for a membership the import source bills;
     *                            `malformed` naming `day` for a day on or before the last day the
     *                            account's memberships were paid for; `unavailable` when another write
     *                            of the account holds it past the wait.
     *
     * @throws \LogicException When no transaction is open, or the day is not `Y-m-d`.
     * @throws RecordGone When the person who pays was merged into another.
     */
    public function beginAgain(Membership $membership, ?string $day = null): BillingDay|Refusal
    {
        $this->inTransaction();
        $day = $this->dayOrToday($day);
        $stored = $this->held($membership);
        if ($stored->isInChargeElsewhere()) {
            return $this->inChargeElsewhere();
        }
        $account = BillingAccount::of($stored);
        if (! $this->lock($account)) {
            return $this->busy();
        }
        $newest = $this->newestRow($account);
        if ($newest !== null && ($newest->counted_from === $day || $this->anotherRunning($account, $stored))) {
            return new BillingDay($newest->counted_from);
        }
        $paid = $this->lastPaid($this->membershipsOn($account));
        if ($paid['open'] || ($paid['last'] !== null && $day <= $paid['last'])) {
            $through = $paid['open'] ? 'with no last day' : "through {$paid['last']}";

            return new Refusal(
                RefusalCode::Malformed,
                "A member who comes back starts a new billing day after the last day paid for, and this account is paid for {$through}.",
                'The day a member comes back on is after the last paid day of the account\'s memberships.',
                ['day' => 'is not after the last day the account was paid for'],
            );
        }

        return $this->write($account, $day, $stored);
    }

    /**
     * Write the billing day of a membership handed over from the import source (MIG-14, MIG-17), inside
     * the step that changes the biller, before or after the biller changes: from the spans the import
     * recorded, the day after the last paid-through day, or that span's first day where it gives the same
     * billing day (R186). Run again, or after a term paid here, it answers the day it wrote. Where another
     * membership billed here on the account has not ended, or the account has that day already, it writes
     * nothing and answers the account's day.
     *
     * @param  Membership  $membership  The membership handed over.
     * @return BillingDay|Refusal A refusal: `malformed` naming `membership` where the import recorded no
     *                            paid span with a last day, so the source would charge on no day;
     *                            `unavailable` when another write of the account holds it past the wait.
     *
     * @throws \LogicException When no transaction is open.
     * @throws RecordGone When the person who pays was merged into another.
     */
    public function takeOver(Membership $membership): BillingDay|Refusal
    {
        $this->inTransaction();
        $stored = $this->held($membership);
        $mirrored = $this->fromMirror($stored);
        if ($mirrored === null) {
            return new Refusal(
                RefusalCode::Malformed,
                'This membership has no paid-through day to count a billing day from.',
                'A membership handed over from the import source has a paid span with a last day, and the billing day is the day after it.',
                ['membership' => 'has no paid span with a last day'],
            );
        }
        $account = BillingAccount::of($stored);
        if (! $this->lock($account)) {
            return $this->busy();
        }
        $newest = $this->newestRow($account);
        if ($newest !== null && ($this->handedOverAlready($account, $stored) || $this->anotherRunning($account, $stored) || $newest->counted_from === $mirrored->countedFrom)) {
            return new BillingDay($newest->counted_from);
        }

        return $this->write($account, $mirrored->countedFrom, $stored);
    }

    /**
     * A merge of two people who each pay for a membership billed here that has not ended, on accounts
     * with different billing days, is refused: an admin first ends the membership made by mistake, as two
     * people in different households are first taken out of one.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        if (! $this->present()) {
            return null;
        }
        $from = $this->sideOf($merge->from, $merge);
        $to = $this->sideOf($merge->to, $merge);
        if ($from['running'] !== null && $to['running'] !== null && $from['day'] !== null && $to['day'] !== null && $from['day'] !== $to['day']) {
            return new Refusal(
                RefusalCode::BillingDayConflict,
                'Both records pay for a running membership, each on its own billing day. End the one made by mistake, then merge.',
                'Each record pays for a membership billed here that has not ended, on a different billing day, and a merge never chooses between them (PAY-33, MEM-14).',
            );
        }

        return null;
    }

    /**
     * Move every billing day of the person merged to the person kept, each row through its audit path,
     * and where both had a day, restate the one the kept account keeps by a new row, whatever order the
     * rows were written in: the day of the one of them that pays for a membership billed here that has
     * not ended; where neither does, the day of the one whose membership was paid for last. Runs before
     * the memberships part moves the people's memberships, its service provider being earlier by name.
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
        $this->write(BillingAccount::person($merge->to->id), $kept['day'], $kept['running'] ?? $kept['paid']['membership']);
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
     * What one side of a merge brings to the kept account: its day, a membership of its own account that
     * is billed here and has not ended, and the last day its memberships were paid for. A membership is
     * on the side's account when it covers no household and its payer is the person, or when a row of the
     * side's names it and its payer is either of the two, since the memberships part may have moved it.
     *
     * @param  Person  $person  The person of that side.
     * @param  PersonMerge  $merge  The merge.
     * @return array{day: ?string, running: ?Membership, paid: array{open: bool, last: ?string, membership: ?Membership}}
     */
    private function sideOf(Person $person, PersonMerge $merge): array
    {
        $account = BillingAccount::person($person->id);
        $named = AccountBillingDay::query()->where('person_id', $person->id)->whereNotNull('membership_id')->pluck('membership_id')->all();
        $memberships = array_values(Membership::query()->whereNull('household_id')->where(static function (Builder $query) use ($person, $named, $merge): void {
            $query->where('payer_person_id', $person->id)->orWhere(static function (Builder $query) use ($named, $merge): void {
                $query->whereKey($named)->whereIn('payer_person_id', [$merge->from->id, $merge->to->id]);
            });
        })->orderBy('id')->get()->all());
        $running = null;
        foreach ($memberships as $membership) {
            if ($this->isRunningHere($membership)) {
                $running = $membership;
            }
        }
        $newest = $this->newestRow($account);

        return ['day' => $newest?->counted_from, 'running' => $running, 'paid' => $this->lastPaid($memberships)];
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
        $latest = null;
        $latestThrough = null;
        foreach (MembershipPeriod::query()->where('membership_id', $membership->id)->where('recorded_by', PeriodSource::Import)->orderBy('id')->get() as $period) {
            $paidThrough = $this->memberships->paidThrough($period);
            if ($paidThrough === null) {
                return null;
            }
            if ($latestThrough === null || $paidThrough >= $latestThrough) {
                [$latest, $latestThrough] = [$period, $paidThrough];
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
     * An account's newest row, the one with the highest key, which is its day; null where it has none.
     *
     * @param  BillingAccount  $account  The account.
     */
    private function newestRow(BillingAccount $account): ?AccountBillingDay
    {
        return AccountBillingDay::query()->where($account->column(), $account->id)->orderByDesc('id')->first();
    }

    /**
     * Whether a row of the account names a membership.
     *
     * @param  BillingAccount  $account  The account.
     * @param  Membership  $membership  The membership.
     */
    private function namesOnAccount(BillingAccount $account, Membership $membership): bool
    {
        return AccountBillingDay::query()->where($account->column(), $account->id)->where('membership_id', $membership->id)->exists();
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
        foreach (AccountBillingDay::query()->where($account->column(), $account->id)->where('membership_id', $membership->id)->get() as $row) {
            if ($this->days->dayOf($row->created_at) >= $membership->biller_since) {
                return true;
            }
        }

        return false;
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
     * Whether another membership on the account is billed here and has not ended, so the account's day
     * stands for it.
     *
     * @param  BillingAccount  $account  The account.
     * @param  Membership  $membership  The membership the write is for.
     */
    private function anotherRunning(BillingAccount $account, Membership $membership): bool
    {
        foreach ($this->membershipsOn($account) as $other) {
            if ($other->id !== $membership->id && $this->isRunningHere($other)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a membership is billed here and has not ended: good, in grace, paused or suspended now.
     *
     * @param  Membership  $membership  The membership.
     */
    private function isRunningHere(Membership $membership): bool
    {
        return $membership->billed_by === MembershipBiller::Here && in_array($this->standings->membershipAt($membership, $this->days->now()), self::RUNNING, true);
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
     * The last day some memberships were paid for, each span read by its latest correction, and the
     * membership of that day.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return array{open: bool, last: ?string, membership: ?Membership} `open` where a span has no last
     *                                                                   day, so it is paid for still.
     */
    private function lastPaid(array $memberships): array
    {
        $answer = ['open' => false, 'last' => null, 'membership' => null];
        foreach ($memberships as $membership) {
            foreach (MembershipPeriod::query()->where('membership_id', $membership->id)->orderBy('id')->get() as $period) {
                $paidThrough = $this->memberships->paidThrough($period);
                if ($paidThrough === null) {
                    return ['open' => true, 'last' => null, 'membership' => $membership];
                }
                if ($answer['last'] === null || $paidThrough > $answer['last']) {
                    $answer = ['open' => false, 'last' => $paidThrough, 'membership' => $membership];
                }
            }
        }

        return $answer;
    }

    /**
     * Hold the person whose account a write is, where it is a person's, then read the membership again
     * under a shared lock, so the account and the biller are decided from what is stored and a merge
     * that committed meanwhile is seen.
     *
     * @param  Membership  $membership  The membership as the caller has it.
     *
     * @throws RecordGone When the membership is not stored, or the person who pays was merged.
     */
    private function held(Membership $membership): Membership
    {
        $stored = Membership::query()->whereKey($membership->id)->first() ?? throw new RecordGone('The membership is not stored.');
        if ($stored->household_id === null) {
            $this->people->hold(Person::query()->whereKey($stored->payer_person_id)->first() ?? throw new RecordGone('The person who pays is not stored.'));
        }

        return Membership::query()->whereKey($membership->id)->sharedLock()->first() ?? throw new RecordGone('The membership is not stored.');
    }

    /**
     * Write a row for an account.
     *
     * @param  BillingAccount  $account  The account.
     * @param  string  $day  The day it is counted from, `Y-m-d`.
     * @param  ?Membership  $membership  The membership it is written for; null where no membership of a
     *                                   merged account is known.
     */
    private function write(BillingAccount $account, string $day, ?Membership $membership): BillingDay
    {
        $row = new AccountBillingDay([
            'person_id' => $account->household ? null : $account->id,
            'household_id' => $account->household ? $account->id : null,
            'membership_id' => $membership?->id,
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
        return $this->locks->takeForTransaction(self::lockName($account), $this->lockWaitSeconds);
    }

    /**
     * Refuse a write outside a transaction: a day is written with the paid term or the change of biller
     * it belongs to, and a day begun alone would stay when that is not recorded.
     *
     * @throws \LogicException When no transaction is open.
     */
    private function inTransaction(): void
    {
        if ($this->database->transactionLevel() < 1) {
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
        $row = $this->database->selectOne("select exists (select 1 from information_schema.columns where table_schema = current_schema() and table_name = 'billing_days' and column_name = 'membership_id') as present");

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
