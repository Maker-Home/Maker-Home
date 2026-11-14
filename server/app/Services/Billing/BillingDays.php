<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Contracts\Memberships\Memberships;
use App\Contracts\NamedLock;
use App\Contracts\People\Households;
use App\Contracts\People\PersonReferenceHolder;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Billing\AccountBillingDay;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Support\Billing\BillingAccount;
use App\Support\Billing\BillingDay;
use App\Support\Billing\Term;
use App\Support\People\PersonMerge;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;

/**
 * The billing day of each account, the one reader and writer of it (docs/design.md PAY-33, PAY-29, D78,
 * R186, R245; the plan's decision 29). An account is a household where a membership covers one, and
 * otherwise the person who pays. A household's day belongs to the household, so a change of who pays
 * for it moves no day: the new payer is answered the day the household always had.
 *
 * The day is counted from the account's first paid membership term here ({@see begin()}), and a new row
 * is written only when a member comes back after their membership ended ({@see beginAgain()}) or when a
 * membership the import source billed is handed over here ({@see takeOver()}); the account's day is its
 * newest row. For an account whose membership the import source bills no row is read: its day is the
 * day after the mirror's paid-through day, read through {@see Memberships::paidThrough()}, so it follows
 * the latest correction of the span, and shadow billing asks on the day the source would charge (MIG-15).
 * The step that hands the membership over writes the row from that same day, in its own transaction, so
 * the first charge here falls where the source's would have (MIG-17).
 *
 * Every write takes the account's named lock inside its transaction, so a day begun twice at once is
 * one row. A merge of two people moves the merged person's rows to the person kept, through the audit
 * path; where both had one, the newer row is the kept account's day. The code survives a pending
 * migration: while the table is not there every account reads as having no day, and a merge moves
 * nothing.
 */
final readonly class BillingDays implements PersonReferenceHolder
{
    /** How long a write waits for another write of the same account, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  ConnectionInterface  $database  The transaction every write runs in.
     * @param  NamedLock  $locks  The account's lock.
     * @param  Memberships  $memberships  A span's paid-through day as read now.
     * @param  Households  $households  The household a person is in, and who pays for it.
     * @param  MembershipDays  $days  Today, in the organization's days.
     */
    public function __construct(
        private ConnectionInterface $database,
        private NamedLock $locks,
        private Memberships $memberships,
        private Households $households,
        private MembershipDays $days,
    ) {}

    /**
     * The billing day of the account a membership is on: its household's where it covers one, its
     * payer's otherwise; for a membership the import source bills, the day after the mirror's
     * paid-through day.
     *
     * @param  Membership  $membership  The membership.
     * @return ?BillingDay Null where none was begun, or the mirror holds no paid-through day.
     */
    public function forMembership(Membership $membership): ?BillingDay
    {
        return $membership->isInChargeElsewhere() ? $this->fromMirror($membership) : $this->latest(BillingAccount::of($membership));
    }

    /**
     * The billing day of a household's account.
     *
     * @param  Household  $household  The household.
     * @return ?BillingDay Null where none was begun, or the mirror holds no paid-through day.
     */
    public function forHousehold(Household $household): ?BillingDay
    {
        return $this->forAccount(BillingAccount::household($household->id));
    }

    /**
     * The billing day of the account a person pays for now: the household they are the payer of, where
     * a membership covers it, and their own otherwise.
     *
     * @param  Person  $payer  The person.
     * @return ?BillingDay Null where none was begun, or the mirror holds no paid-through day.
     */
    public function forPayer(Person $payer): ?BillingDay
    {
        return $this->forAccount($this->accountPaidBy($payer));
    }

    /**
     * Begin the billing day of a membership's account at its first paid term here: counted from the
     * day given. An account that has a day keeps it, and is answered it, so a day begun twice is one row.
     *
     * @param  Membership  $membership  The membership whose first paid term it is.
     * @param  ?string  $day  The term's first day, `Y-m-d`; today when null.
     * @return BillingDay|Refusal A refusal with code `inChargeElsewhere` for a membership the import
     *                            source bills, whose day is the mirror's; `unavailable` when another
     *                            write of the account holds it past the wait.
     *
     * @throws \LogicException When the day is not `Y-m-d`.
     */
    public function begin(Membership $membership, ?string $day = null): BillingDay|Refusal
    {
        if ($membership->isInChargeElsewhere()) {
            return $this->inChargeElsewhere();
        }
        $day = $this->dayOrToday($day);
        $account = BillingAccount::of($membership);

        return $this->database->transaction(function () use ($account, $day): BillingDay|Refusal {
            if (! $this->lock($account)) {
                return $this->busy();
            }

            return $this->newest($account) ?? $this->write($account, $day);
        });
    }

    /**
     * Begin a new billing day for a member who comes back after their membership ended (PAY-29): their
     * new term starts that day, and that day becomes their billing day. Asked again for the day the
     * account already has, it changes nothing. That the membership had ended is the caller's to know.
     *
     * @param  Membership  $membership  The membership the member comes back on.
     * @param  ?string  $day  The new term's first day, `Y-m-d`; today when null.
     * @return BillingDay|Refusal A refusal: `inChargeElsewhere` for a membership the import source bills;
     *                            `malformed` naming `day` for a day before the one the account has;
     *                            `unavailable` when another write of the account holds it past the wait.
     *
     * @throws \LogicException When the day is not `Y-m-d`.
     */
    public function beginAgain(Membership $membership, ?string $day = null): BillingDay|Refusal
    {
        if ($membership->isInChargeElsewhere()) {
            return $this->inChargeElsewhere();
        }
        $day = $this->dayOrToday($day);
        $account = BillingAccount::of($membership);

        return $this->database->transaction(function () use ($account, $day): BillingDay|Refusal {
            if (! $this->lock($account)) {
                return $this->busy();
            }
            $newest = $this->newest($account);
            if ($newest !== null && $newest->countedFrom === $day) {
                return $newest;
            }
            if ($newest !== null && $day < $newest->countedFrom) {
                return new Refusal(
                    RefusalCode::Malformed,
                    "A member who comes back starts a new billing day after the one they had, {$newest->countedFrom}.",
                    'The day a member comes back on is not before the billing day the account has.',
                    ['day' => 'is before the billing day the account has'],
                );
            }

            return $this->write($account, $day);
        });
    }

    /**
     * Write the billing day of a membership handed over from the import source (MIG-14, MIG-17): the day
     * after the mirror's paid-through day, as it is read while the source billed it. Called by the step
     * that changes the biller, in its transaction, before or after the biller changes. Where the account
     * has that day already it changes nothing.
     *
     * @param  Membership  $membership  The membership handed over.
     * @return BillingDay|Refusal A refusal: `malformed` naming `membership` where the mirror holds no
     *                            paid span with a last day, so the source would charge on no day;
     *                            `unavailable` when another write of the account holds it past the wait.
     */
    public function takeOver(Membership $membership): BillingDay|Refusal
    {
        $mirrored = $this->fromMirror($membership);
        if ($mirrored === null) {
            return new Refusal(
                RefusalCode::Malformed,
                'This membership has no paid-through day to count a billing day from.',
                'A membership handed over from the import source has a paid span with a last day, and the billing day is the day after it.',
                ['membership' => 'has no paid span with a last day'],
            );
        }
        $account = BillingAccount::of($membership);

        return $this->database->transaction(function () use ($account, $mirrored): BillingDay|Refusal {
            if (! $this->lock($account)) {
                return $this->busy();
            }
            $newest = $this->newest($account);

            return $newest !== null && $newest->countedFrom === $mirrored->countedFrom ? $newest : $this->write($account, $mirrored->countedFrom);
        });
    }

    /**
     * Nothing about billing days stops a merge.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move every billing day of the person merged to the person kept, each row through its audit path.
     * Both people's rows are kept, so the kept account's day is the newer of them.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        if (! $this->present()) {
            return;
        }
        foreach (AccountBillingDay::query()->where('person_id', $merge->from->id)->orderBy('id')->get() as $row) {
            $row->person_id = $merge->to->id;
            $row->save();
        }
    }

    /**
     * An account's day: the mirror's where the import source bills its newest membership, its newest
     * row otherwise.
     *
     * @param  BillingAccount  $account  The account.
     */
    private function forAccount(BillingAccount $account): ?BillingDay
    {
        $membership = $this->newestMembership($account);

        return $membership !== null && $membership->isInChargeElsewhere() ? $this->fromMirror($membership) : $this->latest($account);
    }

    /**
     * The account a person pays for now: the household they are the payer of, where a membership covers
     * it, and their own otherwise.
     *
     * @param  Person  $payer  The person.
     */
    private function accountPaidBy(Person $payer): BillingAccount
    {
        $household = $this->households->of($payer);
        if ($household !== null && $this->households->payer($household)->id === $payer->id && Membership::query()->where('household_id', $household->id)->exists()) {
            return BillingAccount::household($household->id);
        }

        return BillingAccount::person($payer->id);
    }

    /**
     * The newest membership on an account: of a household, the newest that covers it; of a person, the
     * newest they pay for that covers no household.
     *
     * @param  BillingAccount  $account  The account.
     */
    private function newestMembership(BillingAccount $account): ?Membership
    {
        $query = Membership::query();
        $query = $account->household ? $query->where('household_id', $account->id) : $query->where('payer_person_id', $account->id)->whereNull('household_id');

        return $query->orderByDesc('id')->first();
    }

    /**
     * The day after the mirror's paid-through day of a membership, each span read by its latest
     * correction; null where it has no span, or a span with no last day.
     *
     * @param  Membership  $membership  The membership.
     */
    private function fromMirror(Membership $membership): ?BillingDay
    {
        $last = null;
        foreach (MembershipPeriod::query()->where('membership_id', $membership->id)->orderBy('id')->get() as $period) {
            $paidThrough = $this->memberships->paidThrough($period);
            if ($paidThrough === null) {
                return null;
            }
            $last = $last === null ? $paidThrough : max($last, $paidThrough);
        }

        return $last === null ? null : new BillingDay(Term::addDays($last, 1));
    }

    /**
     * An account's newest row as its day, or null; null for every account while the table is not there.
     *
     * @param  BillingAccount  $account  The account.
     */
    private function latest(BillingAccount $account): ?BillingDay
    {
        return $this->present() ? $this->newest($account) : null;
    }

    /**
     * An account's newest row as its day, or null.
     *
     * @param  BillingAccount  $account  The account.
     */
    private function newest(BillingAccount $account): ?BillingDay
    {
        $row = AccountBillingDay::query()->where($account->column(), $account->id)->orderByDesc('id')->first();

        return $row === null ? null : new BillingDay($row->counted_from);
    }

    /**
     * Write a row for an account.
     *
     * @param  BillingAccount  $account  The account.
     * @param  string  $day  The day it is counted from, `Y-m-d`.
     */
    private function write(BillingAccount $account, string $day): BillingDay
    {
        $row = new AccountBillingDay([
            'person_id' => $account->household ? null : $account->id,
            'household_id' => $account->household ? $account->id : null,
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
        return $this->locks->takeForTransaction('billing.day:'.$account->column().':'.$account->id, self::LOCK_WAIT_SECONDS);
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
     * Whether the table is there to be read, so the code survives its pending migration.
     */
    private function present(): bool
    {
        $row = $this->database->selectOne("select to_regclass('billing_days') is not null as present");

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
