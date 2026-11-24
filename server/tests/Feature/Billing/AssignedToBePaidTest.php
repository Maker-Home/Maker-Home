<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Contracts\Memberships\Memberships;
use App\Contracts\Memberships\MembershipStandings;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceState;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Memberships\Standing;
use App\Jobs\Billing\VoidEndedTerms;
use App\Jobs\SignInPages\SendSetUpLink;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Memberships\GraceExtension;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Audit\MigrationWindow;
use App\Services\Billing\BillingDays;
use App\Services\Billing\BillingSchedule;
use App\Services\Billing\FirstTermInvoices;
use App\Services\Billing\MembershipTermPaid;
use App\Services\Ledger\LedgerNotices;
use App\Services\Ledger\LedgerReader;
use App\Services\Ledger\PaidLineHandlers;
use App\Services\Memberships\GraceExtensionWriter;
use App\Services\Memberships\MembershipService;
use App\Support\ActedBy;
use App\Support\Billing\BillingRun;
use App\Support\Memberships\MembershipFacts;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Checkouts\CheckoutsTestCase;
use Tests\Support\FakeActorContext;

/**
 * A membership an admin assigns to be paid (docs/design.md MEM-11, D309, PAY-13, R639): it is opened
 * pending, with one ordinary invoice for its first term from today at the plan's price, due today, the
 * payer's credit spent on it and nothing charged, even to a saved card, and the payer is told of it once.
 * Paid by cash an admin records, or through a checkout, it stands good from its first day, which is its
 * billing day, and renews as any membership billed here. Ended, canceled, or unpaid past the plan's grace
 * from its first day, its bill is refused `termEnded` and voided by the nightly void, and the membership
 * stays pending; it is refused an extension of grace, and a row of one from an earlier state gives its bill nothing (PAY-26). Assigning refuses a person a membership already covers, and the input that does not fit
 * the sort, and writes nothing then. A person who has never signed in is sent the link that sets up their
 * sign-in. Two calls with one key assign once.
 */
final class AssignedToBePaidTest extends CheckoutsTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->make(PaidLineHandlers::class)->register(InvoiceLineType::MembershipTerm, fn (): MembershipTermPaid => $this->app->make(MembershipTermPaid::class));
        // The memberships are read afresh, so their invoices go through this test's ledger and price quote.
        $this->app->forgetInstance(MembershipService::class);
        $this->app->forgetInstance(Memberships::class);
        $this->app->forgetInstance(FirstTermInvoices::class);
    }

    public function test_one_to_be_paid_is_pending_with_one_invoice_for_its_first_term_no_charge_and_one_notice(): void
    {
        $plugin = $this->fakePlugin();
        [, $as] = $this->admin();
        $holder = $this->people->person();
        $this->savedFake($holder, $plugin);
        $plan = $this->fixture->plan();

        $answer = $this->assign($holder, $plan, $as)->assertStatus(201)
            ->assertJsonPath('standing', 'pending')->assertJsonPath('startedOn', null)->assertJsonPath('paidThrough', null)
            ->assertJsonPath('assignedWithoutCharge', false)->assertJsonPath('assignment', null)->assertJsonPath('endsOn', null);
        $membership = $this->membership((string) $answer->json('id'));

        $invoice = $this->firstInvoice($membership);
        $this->assertSame([LedgerInvoiceType::Joining, $holder->id, $this->ledgerRows->day(0)], [$invoice->type, $invoice->payer_person_id, $invoice->due_on]);
        $line = $this->stored(InvoiceLine::class)->where('invoice_id', $invoice->id)->sole();
        $term = $this->fixture->day(0);
        $this->assertSame([InvoiceLineType::MembershipTerm, $membership->public_id, $term, 2500], [$line->type, $line->for_record, $line->term_starts_on, $this->app->make(LedgerReader::class)->view($invoice)->owed()]);
        $this->assertSame(MembershipFacts::addDays(CarbonImmutable::parse($term)->addMonthNoOverflow()->format('Y-m-d'), -1), $line->term_ends_on, 'A whole term of the plan from today.');
        $this->assertSame(1, $this->stored(Invoice::class)->where('payer_person_id', $holder->id)->count(), 'One invoice.');
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $holder->id)->count(), 'Nothing is charged, though a card is saved.');
        $this->work();
        $this->assertSame([], $this->company->taken);
        $this->assertSame([LedgerNotices::INVOICE_RAISED], $this->noticesQueued($invoice->public_id), 'The payer is told once.');
        $this->assertSame(Standing::Pending, $this->app->make(MembershipStandings::class)->personNow($holder)->standing);
        $this->assertFalse($membership->isSponsored());
        $this->assertNull($membership->assigned_by_person_id, 'Who assigned it is the audit trail\'s.');
    }

    public function test_paid_by_cash_it_is_good_from_its_first_day_and_then_renews(): void
    {
        $plugin = $this->fakePlugin();
        [, $as] = $this->admin();
        $holder = $this->people->person();
        $this->savedFake($holder, $plugin);
        $membership = $this->membership((string) $this->assign($holder, $this->fixture->plan(), $as)->assertStatus(201)->json('id'));
        $invoice = $this->firstInvoice($membership);
        [, $desk] = $this->signedIn([Permission::MoneyPaymentCreate, Permission::MoneyAccountView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $this->callOperationFromRead('POST', '/api/v1/invoices/'.$invoice->public_id.'/payments', ['amount' => ['amount' => 2500, 'currency' => self::CURRENCY], 'method' => 'cash', 'receivedOn' => $this->ledgerRows->day(0)], $desk)->assertStatus(201);

        $line = $this->stored(InvoiceLine::class)->where('invoice_id', $invoice->id)->sole();
        $this->assertSame(Standing::Good, $this->app->make(MembershipStandings::class)->personNow($holder)->standing);
        [, $own] = $this->signedIn(person: $holder);
        $this->callOperation('GET', '/api/v1/memberships/'.$membership->public_id, headers: $own)->assertStatus(200)
            ->assertJsonPath('startedOn', $this->fixture->day(0))->assertJsonPath('paidThrough', $line->term_ends_on)->assertJsonPath('standing', 'good');

        $due = MembershipFacts::addDays((string) $line->term_ends_on, 1);
        $this->travelTo(CarbonImmutable::parse($due.' 10:00:00', 'UTC'));
        $run = $this->actors->actingAs(FakeActorContext::job('queuedJob:billing'), fn (): mixed => $this->app->make(BillingSchedule::class)->run($holder, $due));

        $this->assertInstanceOf(BillingRun::class, $run);
        $renewal = $this->stored(InvoiceLine::class)->where('for_record', $membership->public_id)->where('term_starts_on', $due)->sole();
        $this->assertSame(LedgerInvoiceType::Renewal, $this->stored(Invoice::class)->whereKey($renewal->invoice_id)->sole()->type, 'Its next term renews on the billing day its first term began.');
    }

    public function test_paid_through_a_checkout_it_is_good(): void
    {
        $plugin = $this->fakePlugin();
        [, $as] = $this->admin();
        $holder = $this->people->withSignIn();
        $membership = $this->membership((string) $this->assign($holder, $this->fixture->plan(), $as)->assertStatus(201)->json('id'));
        [, $own] = $this->signedIn(person: $holder);

        $started = $this->start($this->firstInvoice($membership), $plugin, $own)->assertStatus(201);
        $this->complete((string) $started->json('checkout.id'), (string) $started->json('secret'))->assertStatus(202);
        $this->work();

        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($this->firstInvoice($membership))->owed());
        $this->assertSame(Standing::Good, $this->app->make(MembershipStandings::class)->personNow($holder)->standing);
    }

    public function test_unpaid_past_the_grace_from_its_first_day_its_bill_is_refused_and_voided_and_the_membership_stays_pending(): void
    {
        $plugin = $this->fakePlugin();
        [, $as] = $this->admin();
        $holder = $this->people->person();
        $this->savedFake($holder, $plugin);
        $membership = $this->membership((string) $this->assign($holder, $this->fixture->plan(1, 7), $as)->assertStatus(201)->json('id'));
        $invoice = $this->firstInvoice($membership);

        $this->travel(7)->days();
        $this->runVoids();
        $this->assertSame(LedgerInvoiceState::Open, $this->app->make(LedgerReader::class)->view($invoice)->state(), 'On the grace\'s last day it can still be paid.');

        $this->travel(1)->days();
        [, $desk] = $this->signedIn([Permission::MoneyPaymentCreate, Permission::MoneyAccountView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->callOperationFromRead('POST', '/api/v1/invoices/'.$invoice->public_id.'/payments', ['amount' => ['amount' => 2500, 'currency' => self::CURRENCY], 'method' => 'cash', 'receivedOn' => $this->ledgerRows->day(0)], $desk)
            ->assertStatus(409)->assertJsonPath('error.code', 'termEnded');
        $this->runVoids();
        $this->runVoids();

        $reader = $this->app->make(LedgerReader::class);
        $this->assertSame([LedgerInvoiceState::Void, 0], [$reader->view($invoice)->state(), $reader->view($invoice)->owed()]);
        $this->assertSame(Standing::Pending, $this->app->make(MembershipStandings::class)->membershipAt($membership, new \DateTimeImmutable), 'It never lapses, having never been paid.');
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $holder->id)->count());
    }

    public function test_a_pending_one_is_refused_an_extension_and_a_row_of_an_earlier_state_leaves_its_bill_to_the_plans_grace(): void
    {
        $this->freezeTime();
        $plugin = $this->fakePlugin();
        [, $as] = $this->admin();
        $holder = $this->people->person();
        $this->savedFake($holder, $plugin);
        $membership = $this->membership((string) $this->assign($holder, $this->fixture->plan(1, 7), $as)->assertStatus(201)->json('id'));
        $invoice = $this->firstInvoice($membership);
        $admin = $this->people->person();

        $refused = $this->app->make(GraceExtensionWriter::class)->extend($membership, ActedBy::person($admin), $this->ledgerRows->day(10), 'Paying at the front desk next week.');

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame([RefusalCode::NotInGrace, 'You can extend grace only while a membership is in grace.'], [$refused->code, $refused->message]);
        $this->assertSame(0, $this->stored(GraceExtension::class)->where('membership_id', $membership->id)->count(), 'Nothing is written.');
        // A row from a state it was in before, as of a membership whose paid terms were all given back.
        $this->app->make(MigrationWindow::class)->during(static function () use ($membership, $admin): void {
            DB::table('grace_extensions')->insert(['public_id' => 'Gx'.bin2hex(random_bytes(10)), 'membership_id' => $membership->id, 'until' => CarbonImmutable::now()->addDays(10)->format('Y-m-d'), 'reason' => 'An earlier extension.', 'extended_by_person_id' => $admin->id, 'created_at' => now(), 'updated_at' => now()]);
        });
        $reader = $this->app->make(LedgerReader::class);

        $this->travel(7)->days();
        $this->runVoids();
        $this->assertSame(LedgerInvoiceState::Open, $reader->view($invoice)->state(), 'On the plan\'s last day of grace it can still be paid.');
        $this->travel(1)->days();
        $this->runVoids();
        $this->runVoids();

        $this->assertSame(LedgerInvoiceState::Void, $reader->view($invoice)->state(), 'The row gives the bill nothing.');
        $this->assertSame(Standing::Pending, $this->app->make(MembershipStandings::class)->membershipAt($membership, CarbonImmutable::now()));
    }

    public function test_credit_below_the_price_is_spent_the_rest_is_owing_and_the_void_after_the_grace_gives_it_back(): void
    {
        [, $as] = $this->admin();
        $holder = $this->people->person();
        $this->assertNotInstanceOf(Refusal::class, $this->ledger()->giveCredit($holder, new Money(1000, self::CURRENCY), 'Left from an overpayment.'));
        $reader = $this->app->make(LedgerReader::class);

        $membership = $this->membership((string) $this->assign($holder, $this->fixture->plan(1, 7), $as)->assertStatus(201)->assertJsonPath('standing', 'pending')->json('id'));
        $invoice = $this->firstInvoice($membership);

        $this->assertSame(1500, $reader->view($invoice)->owed(), 'The credit pays part of the term.');
        $this->assertSame(0, $reader->balance($holder)->inCredit->amount);
        $this->assertSame(Standing::Pending, $this->app->make(MembershipStandings::class)->personNow($holder)->standing);
        $this->assertSame([LedgerNotices::INVOICE_RAISED], $this->noticesQueued($invoice->public_id), 'The payer is told of what is left.');

        $this->travel(8)->days();
        $this->runVoids();

        $this->assertSame(LedgerInvoiceState::Void, $reader->view($invoice)->state());
        $this->assertSame(1000, $reader->balance($holder)->inCredit->amount, 'The void gives the credit back.');
        $this->assertSame(Standing::Pending, $this->app->make(MembershipStandings::class)->personNow($holder)->standing);
    }

    public function test_credit_that_covers_the_price_makes_it_good_from_today_with_its_billing_day_begun_and_no_invoice_mail(): void
    {
        [, $as] = $this->admin();
        $holder = $this->people->person();
        $this->assertNotInstanceOf(Refusal::class, $this->ledger()->giveCredit($holder, new Money(3000, self::CURRENCY), 'Left from an overpayment.'));
        $reader = $this->app->make(LedgerReader::class);

        $membership = $this->membership((string) $this->assign($holder, $this->fixture->plan(), $as)->assertStatus(201)
            ->assertJsonPath('standing', 'good')->assertJsonPath('startedOn', $this->fixture->day(0))->json('id'));
        $invoice = $this->firstInvoice($membership);

        $this->assertSame(0, $reader->view($invoice)->owed());
        $this->assertSame(500, $reader->balance($holder)->inCredit->amount, 'What the term did not take stays in credit.');
        $this->assertSame($this->fixture->day(0), $this->app->make(BillingDays::class)->forMembership($membership)?->countedFrom, 'Its first day is its billing day.');
        $this->assertSame(Standing::Good, $this->app->make(MembershipStandings::class)->personNow($holder)->standing);
        foreach ($this->noticesQueued($invoice->public_id) as $notice) {
            $this->runNotice($notice, $invoice->public_id);
        }
        $this->assertSame([], array_values(array_filter($this->notifier->sent, static fn (array $sent): bool => $sent['key'] === LedgerNotices::INVOICE_RAISED)), 'No invoice is mailed.');
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $holder->id)->count());
    }

    public function test_ended_or_canceled_its_bill_is_refused_and_voided(): void
    {
        [$admin, $as] = $this->admin();
        $ended = $this->membership((string) $this->assign($this->people->person(), $this->fixture->plan(), $as)->assertStatus(201)->json('id'));
        $canceledHolder = $this->people->person();
        $canceled = $this->membership((string) $this->assign($canceledHolder, $this->fixture->plan(), $as)->assertStatus(201)->json('id'));
        $memberships = $this->app->make(Memberships::class);

        $this->assertInstanceOf(Membership::class, $memberships->end($ended, null, 'Assigned by mistake.', ActedBy::person($admin)));
        $this->assertInstanceOf(Membership::class, $memberships->cancel($canceled, ActedBy::person($canceledHolder)));
        [, $desk] = $this->signedIn([Permission::MoneyPaymentCreate, Permission::MoneyAccountView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        foreach ([$ended, $canceled] as $membership) {
            $this->callOperationFromRead('POST', '/api/v1/invoices/'.$this->firstInvoice($membership)->public_id.'/payments', ['amount' => ['amount' => 2500, 'currency' => self::CURRENCY], 'method' => 'cash', 'receivedOn' => $this->ledgerRows->day(0)], $desk)
                ->assertStatus(409)->assertJsonPath('error.code', 'termEnded');
        }
        $this->travel(1)->days();
        $this->runVoids();

        $reader = $this->app->make(LedgerReader::class);
        $this->assertSame([LedgerInvoiceState::Void, LedgerInvoiceState::Void], [$reader->view($this->firstInvoice($ended))->state(), $reader->view($this->firstInvoice($canceled))->state()]);
    }

    public function test_a_person_a_membership_already_covers_is_refused_and_nothing_is_written(): void
    {
        [, $as] = $this->admin();
        $plan = $this->fixture->plan();
        $good = $this->fixture->inGoodStanding();
        $grace = $this->fixture->inGrace();
        $pending = $this->people->person();
        $this->assign($pending, $plan, $as)->assertStatus(201);
        $lapsed = $this->fixture->lapsed();

        foreach (['good' => $this->holderOf($good), 'in grace' => $this->holderOf($grace), 'pending' => $pending] as $standing => $person) {
            $before = [$this->stored(Membership::class)->count(), $this->stored(Invoice::class)->count()];
            foreach ([false, true] as $free) {
                $this->assign($person, $plan, $as, $free)->assertStatus(409)->assertJsonPath('error.code', 'alreadyMember');
            }
            $this->assertSame($before, [$this->stored(Membership::class)->count(), $this->stored(Invoice::class)->count()], $standing);
        }
        $this->assign($this->holderOf($lapsed), $plan, $as)->assertStatus(201);
    }

    public function test_a_household_larger_than_the_plan_or_a_term_that_cannot_be_priced_is_refused_and_nothing_is_written(): void
    {
        [, $as] = $this->admin();
        ['adult' => $adult] = $this->people->household();
        $before = [$this->stored(Membership::class)->count(), $this->stored(Invoice::class)->count()];

        $this->assign($adult, $this->fixture->plan(2), $as)->assertStatus(409)->assertJsonPath('error.code', 'stillDependedOn');
        $this->quotes->refuseWith(RefusalCode::PriceUnavailable);
        $this->assign($this->people->person(), $this->fixture->plan(), $as)->assertJsonPath('error.code', 'priceUnavailable');

        $this->assertSame($before, [$this->stored(Membership::class)->count(), $this->stored(Invoice::class)->count()]);
    }

    public function test_on_a_family_plan_it_covers_the_household_and_is_invoiced_to_its_payer(): void
    {
        [, $as] = $this->admin();
        ['adult' => $adult, 'payer' => $payer, 'household' => $household] = $this->people->household();

        $membership = $this->membership((string) $this->assign($adult, $this->fixture->plan(4), $as)->assertStatus(201)->json('id'));

        $this->assertSame([$household->id, $payer->id], [$membership->household_id, $membership->payer_person_id]);
        $this->assertSame($payer->id, $this->firstInvoice($membership)->payer_person_id);
        $this->assertSame(Standing::Pending, $this->app->make(MembershipStandings::class)->personNow($adult)->standing);
    }

    public function test_input_that_does_not_fit_the_sort_or_comes_without_a_key_is_refused(): void
    {
        [, $as] = $this->admin();
        $person = $this->people->person();
        $plan = $this->fixture->plan();
        $body = ['personId' => $person->public_id, 'planId' => $plan->public_id];
        $before = $this->stored(Membership::class)->count();

        foreach ([
            'reason' => [...$body, 'withoutCharge' => false, 'reason' => 'Only for a sponsored one.'],
            'endsOn' => [...$body, 'withoutCharge' => false, 'endsOn' => $this->fixture->day(30)],
            'withoutCharge' => $body,
        ] as $field => $sent) {
            $this->callOperationFromRead('POST', '/api/v1/memberships', $sent, $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => [$field]]]);
        }
        $this->callOperationFromRead('POST', '/api/v1/memberships', [...$body, 'withoutCharge' => true], $as)->assertStatus(400)->assertJsonPath('error.fields.reason', 'A sponsored membership says why.');
        $this->freshKeyForEachWrite = false;
        $this->callOperationFromRead('POST', '/api/v1/memberships', [...$body, 'withoutCharge' => false], $as)->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');

        $this->assertSame($before, $this->stored(Membership::class)->count());
    }

    public function test_two_calls_with_one_key_assign_once_and_raise_one_invoice(): void
    {
        [, $as] = $this->admin();
        $holder = $this->people->person();
        $headers = [...$as, 'Idempotency-Key' => 'assign-'.$this->unknownId()->value];
        $body = ['personId' => $holder->public_id, 'planId' => $this->fixture->plan()->public_id, 'withoutCharge' => false];

        $first = $this->callOperationFromRead('POST', '/api/v1/memberships', $body, $headers)->assertStatus(201);
        $again = $this->callOperationFromRead('POST', '/api/v1/memberships', $body, $headers)->assertStatus(201);

        $this->assertSame($first->getContent(), $again->getContent());
        $this->assertSame(1, $this->stored(Membership::class)->where('person_id', $holder->id)->count());
        $invoice = $this->firstInvoice($this->membership((string) $first->json('id')));
        $this->assertSame(1, $this->stored(Invoice::class)->where('payer_person_id', $holder->id)->count());
        $this->assertSame([LedgerNotices::INVOICE_RAISED], $this->noticesQueued($invoice->public_id));
    }

    public function test_a_person_who_has_never_signed_in_is_sent_the_set_up_link_once_and_one_who_has_none(): void
    {
        [, $as] = $this->admin();
        $never = $this->people->withSignIn();
        $signedIn = $this->people->withSignIn();
        $this->callers->signedIn($signedIn);
        $sponsored = $this->people->withSignIn();

        $this->assign($never, $this->fixture->plan(), $as)->assertStatus(201);
        $this->assign($signedIn, $this->fixture->plan(), $as)->assertStatus(201);
        $this->assign($sponsored, $this->fixture->plan(), $as, true)->assertStatus(201);
        $this->assign($sponsored, $this->fixture->plan(), $as, true)->assertStatus(409);

        $links = $this->setUpLinksQueued();
        $this->assertSame(1, count(array_filter($links, static fn (string $id): bool => $id === $never->public_id)), 'One to be paid.');
        $this->assertSame(1, count(array_filter($links, static fn (string $id): bool => $id === $sponsored->public_id)), 'A sponsored one, and none for the assignment refused.');
        $this->assertNotContains($signedIn->public_id, $links, 'A person who has signed in is sent none.');
    }

    /**
     * An admin who may assign a membership and see the person given it.
     *
     * @return array{0: Person, 1: array<string, string>}
     */
    private function admin(): array
    {
        return $this->signedIn([Permission::MembersFreeMonthGrantCreate, Permission::MembersFreeMonthGrantDelete, Permission::MembersMembershipCreate, Permission::MembersMembershipEnd, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
    }

    /**
     * Assign a person a membership, to be paid unless said otherwise, under a fresh key.
     *
     * @param  Person  $person  Who is given it.
     * @param  Plan  $plan  The plan.
     * @param  array<string, string>  $as  The admin's headers.
     * @param  bool  $withoutCharge  True for a sponsored one.
     * @return TestResponse<Response>
     */
    private function assign(Person $person, Plan $plan, array $as, bool $withoutCharge = false): TestResponse
    {
        $body = ['personId' => $person->public_id, 'planId' => $plan->public_id, 'withoutCharge' => $withoutCharge];

        return $this->callOperationFromRead('POST', '/api/v1/memberships', $withoutCharge ? [...$body, 'reason' => 'Sponsored by a local business.'] : $body, [...$as, 'Idempotency-Key' => 'assign-'.$this->unknownId()->value]);
    }

    /**
     * A membership as stored, by its public id.
     *
     * @param  string  $publicId  Its public id.
     */
    private function membership(string $publicId): Membership
    {
        return $this->stored(Membership::class)->where('public_id', $publicId)->sole();
    }

    /**
     * The invoice of a membership's first term.
     *
     * @param  Membership  $membership  The membership.
     */
    private function firstInvoice(Membership $membership): Invoice
    {
        return $this->stored(Invoice::class)->where('origin_key', FirstTermInvoices::ORIGIN_KEY_PREFIX.$membership->public_id)->sole();
    }

    /**
     * Who holds and pays for a membership of one person.
     *
     * @param  Membership  $membership  The membership.
     */
    private function holderOf(Membership $membership): Person
    {
        return $this->stored(Person::class)->whereKey($membership->payer_person_id)->sole();
    }

    /**
     * The people a set-up link was asked for, by public id, in the order asked.
     *
     * @return list<string>
     */
    private function setUpLinksQueued(): array
    {
        $ids = [];
        foreach (DB::table('jobs')->orderBy('id')->get() as $job) {
            $command = json_decode((string) $job->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $made = is_string($command) ? unserialize($command, ['allowed_classes' => [SendSetUpLink::class]]) : null;
            if ($made instanceof SendSetUpLink) {
                $ids[] = $made->personId;
            }
        }

        return $ids;
    }

    /**
     * Run the hourly void of ended terms, as the scheduler does.
     */
    private function runVoids(): void
    {
        $this->actors->actingAs(FakeActorContext::job(VoidEndedTerms::key()), fn (): mixed => $this->app->call([new VoidEndedTerms, 'handle']));
    }
}
