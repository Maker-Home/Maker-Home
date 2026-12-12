<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Contracts\Memberships\MembershipRepository;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\MembershipWriter;
use App\Models\Billing\AccountBillingDay;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\People\Person;
use App\Services\Billing\BillingDays;
use App\Support\Billing\BillingDay;
use App\Support\Memberships\NewMembership;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Memberships\MembershipsTestCase;

/**
 * The billing day a hand-over from the import source would write, read without writing it
 * (docs/design.md MIG-14, MIG-17, PAY-33): for each case of the rule, what is read before the hand-over
 * is what the hand-over then writes or answers for the same membership. With no paid span with a last day
 * none is read and the hand-over is refused; with no row on the account, or a row standing for nothing
 * running, the day after the paid-through day; handed over already, the account's day; beside another
 * membership running here, or on an account already on that day, the account's day. Reading writes
 * nothing.
 */
final class TakeOverDaysTest extends MembershipsTestCase
{
    private BillingDays $billingDays;

    private MembershipRepository $memberships;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->billingDays = $this->app->make(BillingDays::class);
        $this->memberships = $this->app->make(MembershipRepository::class);
    }

    public function test_with_no_paid_span_with_a_last_day_none_is_read_and_the_hand_over_is_refused(): void
    {
        $membership = $this->actors->actingAs(self::importActor(), fn (): Membership|Refusal => $this->memberships->create(new NewMembership($this->people->person(), $this->fixture->plan(), billedBy: MembershipBiller::ImportSource)));
        $this->assertInstanceOf(Membership::class, $membership);

        $this->assertNull($this->billingDays->takeOverDays([$this->reread($membership)])[$membership->id]);
        $answer = DB::transaction(fn (): BillingDay|Refusal => $this->billingDays->takeOver($this->reread($membership)));
        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame(RefusalCode::InvalidArgument, $answer->code);
    }

    public function test_with_no_row_on_the_account_the_day_after_the_paid_through_day_is_read_and_written(): void
    {
        $membership = $this->billedElsewhere(-20, 30);
        $entries = $this->auditEntries();

        $read = $this->read($membership);

        $this->assertSame($entries, $this->auditEntries(), 'Reading writes nothing.');
        $this->assertSame($this->fixture->day(31), $read);
        $this->assertSame($read, $this->handOver($membership));
    }

    public function test_handed_over_already_the_accounts_day_is_read_and_answered(): void
    {
        $membership = $this->billedElsewhere(-60, -31);
        $this->handOver($membership);
        $this->begin($this->reread($membership), $this->fixture->day(0));
        $rows = $this->rowsOf($membership->payer_person_id);

        $read = $this->read($membership);

        $this->assertSame($this->fixture->day(0), $read, 'The day the member came back on, not the mirror\'s.');
        $this->assertSame($read, $this->handOver($membership));
        $this->assertSame($rows, $this->rowsOf($membership->payer_person_id), 'Answered, and nothing written.');
    }

    public function test_beside_another_membership_running_here_the_accounts_day_is_read_and_written(): void
    {
        $payer = $this->people->person();
        $running = $this->paid($payer, -10, 20);
        $this->begin($running, $this->fixture->day(-10));
        $beside = $this->billedElsewhere(-20, 30, $payer);
        $alone = $this->billedElsewhere(-20, 40);

        $read = $this->billingDays->takeOverDays([$this->reread($beside), $this->reread($alone)]);

        [$besideDay, $aloneDay] = [$read[$beside->id], $read[$alone->id]];
        $this->assertNotNull($besideDay);
        $this->assertNotNull($aloneDay);
        $this->assertSame($this->fixture->day(-10), $besideDay->countedFrom);
        $this->assertTrue($aloneDay->isOn($this->fixture->day(41)), 'Read together, each by its own account.');
        $this->assertSame($besideDay->countedFrom, $this->handOver($beside));
        $this->assertSame($aloneDay->countedFrom, $this->handOver($alone));
    }

    public function test_on_an_account_already_on_that_day_the_accounts_day_is_read_and_written(): void
    {
        $payer = $this->people->person();
        $ended = $this->paid($payer, -90, -60);
        $this->begin($ended, $this->fixture->day(31));
        $membership = $this->billedElsewhere(-20, 30, $payer);

        $read = $this->read($membership);

        $this->assertSame($this->fixture->day(31), $read);
        $this->assertSame($read, $this->handOver($membership));
        $this->assertSame($membership->id, $this->stored(AccountBillingDay::class)->where('person_id', $payer->id)->orderByDesc('id')->first()?->membership_id, 'Restated by a row naming it.');
    }

    public function test_on_an_account_whose_day_stands_for_nothing_running_the_day_after_the_paid_through_day_is_read_and_written(): void
    {
        $payer = $this->people->person();
        $ended = $this->paid($payer, -60, -30);
        $this->begin($ended, $this->fixture->day(-60));
        $membership = $this->billedElsewhere(-20, 30, $payer);

        $read = $this->read($membership);

        $this->assertSame($this->fixture->day(31), $read);
        $this->assertSame($read, $this->handOver($membership));
    }

    /**
     * The day read for one membership as it is stored now.
     *
     * @param  Membership  $membership  The membership.
     */
    private function read(Membership $membership): ?string
    {
        return $this->billingDays->takeOverDays([$this->reread($membership)])[$membership->id]?->countedFrom;
    }

    /**
     * Hand a membership over as the switch does, in one transaction with the change of biller, and give
     * the day written or answered.
     *
     * @param  Membership  $membership  The membership.
     */
    private function handOver(Membership $membership): string
    {
        return DB::transaction(function () use ($membership): string {
            $stored = $this->reread($membership);
            $day = $this->billingDays->takeOver($stored);
            $this->assertInstanceOf(BillingDay::class, $day, $day instanceof Refusal ? $day->devMessage : '');
            $this->memberships->changeBiller($stored, MembershipBiller::Here);

            return $day->countedFrom;
        });
    }

    /**
     * Begin a membership's day inside a transaction of its own, as its paid term's would be.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $day  The term's first day, `Y-m-d`.
     */
    private function begin(Membership $membership, string $day): void
    {
        $this->assertInstanceOf(BillingDay::class, DB::transaction(fn (): BillingDay|Refusal => $this->billingDays->begin($membership, $day)));
    }

    /**
     * The keys of a person's account's rows.
     *
     * @param  int  $personKey  The person's row key.
     * @return list<int>
     */
    private function rowsOf(int $personKey): array
    {
        return array_values(array_map(intval(...), $this->stored(AccountBillingDay::class)->where('person_id', $personKey)->orderBy('id')->pluck('id')->all()));
    }

    /**
     * A membership of one person billed here, with one paid span, from and to days counted from today.
     *
     * @param  Person  $holder  Who holds and pays for it.
     * @param  int  $from  The span's first day, in days from today.
     * @param  int  $through  Its last paid day, in days from today.
     */
    private function paid(Person $holder, int $from, int $through): Membership
    {
        $membership = $this->memberships->create(new NewMembership($holder, $this->fixture->plan()));
        $this->assertInstanceOf(Membership::class, $membership);
        $this->assertInstanceOf(MembershipPeriod::class, $this->memberships->recordPeriod($membership, $this->fixture->day($from), $this->fixture->day($through), MembershipWriter::Payment));

        return $membership;
    }

    /**
     * A membership the import source bills, with one paid span the import recorded.
     *
     * @param  int  $from  The span's first day, in days from today.
     * @param  int  $through  Its last paid day, in days from today.
     * @param  ?Person  $holder  Who holds and pays for it; a new person when null.
     */
    private function billedElsewhere(int $from, int $through, ?Person $holder = null): Membership
    {
        $holder ??= $this->people->person();
        $plan = $this->fixture->plan();

        return $this->actors->actingAs(self::importActor(), function () use ($holder, $plan, $from, $through): Membership {
            $membership = $this->memberships->create(new NewMembership($holder, $plan, billedBy: MembershipBiller::ImportSource));
            $this->assertInstanceOf(Membership::class, $membership);
            $this->assertInstanceOf(MembershipPeriod::class, $this->memberships->recordPeriod($membership, $this->fixture->day($from), $this->fixture->day($through), MembershipWriter::Import));

            return $membership;
        });
    }

    /**
     * A membership read again.
     *
     * @param  Membership  $membership  The membership.
     */
    private function reread(Membership $membership): Membership
    {
        return $this->stored(Membership::class)->whereKey($membership->id)->sole();
    }
}
