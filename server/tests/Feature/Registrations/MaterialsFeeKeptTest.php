<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Pricing\PriceQuotes;
use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Models\Ledger\Payment;
use App\Models\PaymentReports\RefundOrder;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Registrations\Registration;
use App\Models\Sessions\PricingLevel;
use App\Models\Sessions\Session;
use App\Services\Ledger\Ledger;
use App\Services\Pricing\PricingQuotes;
use App\Services\Registrations\RegistrationReader;
use App\Support\Ledger\NewPayment;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use App\Support\Sessions\SessionTermsSettings;
use Database\Fixtures\PricingFixture;
use Illuminate\Support\Facades\DB;

/**
 * The materials fee kept at a cancel (docs/design.md EVT-7), a payments path tested whole: where a program
 * or a session of an event keeps it, a cancel after the full-refund deadline gives back the seat less the
 * cancellation fee and nothing of the materials fee, to the card or as credit, whoever cancels; where it
 * does not, the fee comes back less the same percent as the seat; before the deadline, and where the
 * organization moved or canceled the session, everything is given back, and a registration without charge
 * keeps nothing. The registration says from when the fee is kept, before the press and in the cancel's
 * answer. The setting stands whatever the time for changing the pricing level. A program that states none
 * follows the organization's setting sessionKeepsMaterialsFee.
 */
final class MaterialsFeeKeptTest extends WalkInsTestCase
{
    /** The session's cancellation fee after the deadline, in whole percent. */
    private const int FEE = 40;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->swap(PriceQuotes::class, $this->app->make(PricingQuotes::class));
    }

    public function test_a_program_of_a_class_and_of_an_event_keeps_the_fee_without_a_time_for_changing(): void
    {
        [, $manager] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramEdit, Permission::EventsProgramView]);
        $level = ['name' => 'Regular', 'memberPrice' => ['amount' => 2000, 'currency' => self::CURRENCY], 'nonmemberPrice' => ['amount' => 3000, 'currency' => self::CURRENCY], 'materialsFee' => ['amount' => 500, 'currency' => self::CURRENCY]];
        $this->callOperation('POST', '/api/v1/programs', ['type' => 'class', 'name' => 'Sample fee program '.bin2hex(random_bytes(3)), 'pricingLevels' => [$level], 'keepsMaterialsFee' => true], [...$manager, 'Idempotency-Key' => 'program-'.$this->unknownId()->value])
            ->assertStatus(201)->assertJsonPath('keepsMaterialsFee', true);

        [, $as] = $this->signedIn([Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit, Permission::EventsSessionView, Permission::EventsSessionPublisherView]);
        $session = $this->leveledSession([['Regular', 2000, 3000, 500], ['Twin', 2000, 3000, 500]]);
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$this->programOf($session)->public_id, ['keepsMaterialsFee' => true, 'pricingLevelChangeHoursBefore' => null], $manager)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertStatus(200)->assertJsonPath('keepsMaterialsFee', true);
    }

    public function test_a_program_that_states_none_follows_the_setting_and_null_sent_takes_its_own_away(): void
    {
        [, $manager] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramEdit, Permission::EventsProgramView]);
        [, $as] = $this->signedIn([Permission::EventsSessionView]);
        $this->settings->set(SessionTermsSettings::KEEPS_MATERIALS_FEE, true);
        $level = ['name' => 'Regular', 'memberPrice' => ['amount' => 2000, 'currency' => self::CURRENCY], 'nonmemberPrice' => ['amount' => 3000, 'currency' => self::CURRENCY], 'materialsFee' => ['amount' => 500, 'currency' => self::CURRENCY]];
        $made = $this->callOperation('POST', '/api/v1/programs', ['type' => 'class', 'name' => 'Sample fee program '.bin2hex(random_bytes(3)), 'pricingLevels' => [$level]], [...$manager, 'Idempotency-Key' => 'program-'.$this->unknownId()->value])
            ->assertStatus(201);
        $this->assertArrayNotHasKey('keepsMaterialsFee', (array) $made->json(), 'A program sent none states none.');
        $this->assertNull($this->stored(Program::class)->where('public_id', $made->json('id'))->sole()->keeps_materials_fee);

        $session = $this->keeping(20 * 24);
        $program = $this->programOf($session);
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->public_id, ['keepsMaterialsFee' => false], $manager)->assertStatus(200)->assertJsonPath('keepsMaterialsFee', false);
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertJsonPath('keepsMaterialsFee', false);

        $changed = $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->public_id, ['keepsMaterialsFee' => null], $manager)->assertStatus(200);
        $this->assertArrayNotHasKey('keepsMaterialsFee', (array) $changed->json(), 'Null sent states none.');
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertJsonPath('keepsMaterialsFee', true);

        $this->settings->set(SessionTermsSettings::KEEPS_MATERIALS_FEE, false);
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertJsonPath('keepsMaterialsFee', false);
    }

    public function test_a_cancel_after_the_deadline_keeps_the_materials_fee_where_the_program_states_none_and_the_setting_keeps_it(): void
    {
        $this->settings->set(SessionTermsSettings::KEEPS_MATERIALS_FEE, true);
        [$registration, $as, $session] = $this->paidByCard(20 * 24, keeps: false);
        $this->byHand($this->programOf($session), ['keeps_materials_fee' => null]);

        $this->callOperationFromRead('POST', '/api/v1/registrations/'.$registration->public_id.'/cancel', [], $as)->assertStatus(200)
            ->assertJsonPath('givenBack.amount', 2000 * (100 - self::FEE) / 100);
    }

    public function test_a_cancel_after_the_deadline_gives_back_the_seat_less_the_fee_and_keeps_the_materials_fee_and_says_so_before_and_after(): void
    {
        [$registration, $as, $session] = $this->paidByCard(20 * 24);
        $read = $this->callOperation('GET', '/api/v1/registrations/'.$registration->public_id, headers: $as)->assertStatus(200);
        $deadline = $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertStatus(200)->json('effectiveTerms.fullRefundUntil');
        $this->assertSame(strtotime((string) $deadline), strtotime((string) $read->json('materialsFeeKeptFrom')), 'The fee is kept from the full-refund deadline, and the page says so before the press.');

        $canceled = $this->callOperationFromRead('POST', '/api/v1/registrations/'.$registration->public_id.'/cancel', [], $as)->assertStatus(200)
            ->assertJsonPath('givenBack.amount', 2000 * (100 - self::FEE) / 100)->assertJsonPath('heldAsCredit', null);

        $this->assertSame($read->json('materialsFeeKeptFrom'), $canceled->json('registration.materialsFeeKeptFrom'));
        $this->assertLessThan(strtotime((string) $canceled->json('registration.canceledAt')), strtotime((string) $canceled->json('registration.materialsFeeKeptFrom')), 'Canceled after the fee was kept.');
    }

    public function test_where_the_event_does_not_keep_it_the_materials_fee_comes_back_less_the_same_fee(): void
    {
        [$registration, $as] = $this->paidByCard(20 * 24, keeps: false);
        $this->callOperation('GET', '/api/v1/registrations/'.$registration->public_id, headers: $as)->assertJsonPath('materialsFeeKeptFrom', null);

        $this->callOperationFromRead('POST', '/api/v1/registrations/'.$registration->public_id.'/cancel', [], $as)->assertStatus(200)
            ->assertJsonPath('givenBack.amount', 2500 * (100 - self::FEE) / 100);
    }

    public function test_a_cancel_before_the_deadline_gives_back_everything(): void
    {
        [$registration, $as] = $this->paidByCard(24);

        $this->callOperationFromRead('POST', '/api/v1/registrations/'.$registration->public_id.'/cancel', [], $as)->assertStatus(200)
            ->assertJsonPath('givenBack.amount', 2500);
    }

    public function test_an_admins_cancel_after_the_deadline_keeps_the_fee_too(): void
    {
        [$registration, , , $member] = $this->paidByCard(20 * 24);
        [, $admin] = $this->signedIn([Permission::EventsRegistrationCancel, Permission::EventsRegistrationView, Permission::MembersPersonView]);

        $this->callOperationFromRead('POST', '/api/v1/registrations/'.$registration->public_id.'/cancel', ['reason' => 'Asked at the desk.'], $admin)->assertStatus(200);

        $this->assertSame(2000 * (100 - self::FEE) / 100, $this->stored(RefundOrder::class)->where('person_id', $member->id)->sole()->amount);
    }

    public function test_a_seat_paid_in_cash_gives_back_the_seat_as_credit_and_keeps_the_fee(): void
    {
        $session = $this->keeping(20 * 24);
        $ids = $this->levelIds($session);
        $member = $this->member();
        [, $admin] = $this->signedIn([Permission::EventsRegistrationCreate, Permission::MembersPersonView]);
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/registrations', ['personId' => $member->public_id, 'reason' => 'At the desk.', 'withoutCharge' => false, 'pricingLevelId' => $ids['Regular']], [...$admin, 'Idempotency-Key' => 'admin-'.$this->unknownId()->value])->assertStatus(201);
        $registration = $this->stored(Registration::class)->where('session_id', $session->id)->where('person_id', $member->id)->sole();
        $cash = DB::transaction(fn (): Payment|Refusal => $this->app->make(Ledger::class)->recordPayment(new NewPayment($member, new Money(2500, self::CURRENCY), LedgerPaymentMethod::Cash, 'cash.'.$this->unknownId()->value, $this->ledgerRows->day(0), $this->app->make(RegistrationReader::class)->linesOf($registration), recordedBy: $this->people->person())));
        $this->assertInstanceOf(Payment::class, $cash);

        $this->callOperationFromRead('POST', '/api/v1/registrations/'.$registration->public_id.'/cancel', [], $this->signedIn(person: $member)[1])->assertStatus(200)
            ->assertJsonPath('heldAsCredit.amount', 2000 * (100 - self::FEE) / 100)->assertJsonPath('givenBack', null);
    }

    public function test_an_event_the_organization_moved_after_the_seat_was_taken_gives_everything_back(): void
    {
        [$registration, $as, $session] = $this->paidByCard(20 * 24);
        $this->byHand($session, ['moved_at' => now()->addMinute(), 'move_reason' => 'The room changed.']);
        $this->travel(2)->minutes();
        $this->callOperation('GET', '/api/v1/registrations/'.$registration->public_id, headers: $as)->assertJsonPath('materialsFeeKeptFrom', null);

        $this->callOperationFromRead('POST', '/api/v1/registrations/'.$registration->public_id.'/cancel', [], $as)->assertStatus(200)
            ->assertJsonPath('givenBack.amount', 2500);
    }

    public function test_an_event_the_organization_canceled_keeps_nothing(): void
    {
        [$registration, $as, $session] = $this->paidByCard(20 * 24);
        $this->byHand($session, ['canceled_at' => now(), 'cancel_reason' => 'The instructor is ill.']);

        $this->callOperation('GET', '/api/v1/registrations/'.$registration->public_id, headers: $as)->assertStatus(200)->assertJsonPath('materialsFeeKeptFrom', null);
    }

    public function test_a_registration_without_charge_keeps_nothing(): void
    {
        $session = $this->keeping(20 * 24);
        $member = $this->member();
        [, $admin] = $this->signedIn([Permission::EventsRegistrationCreate, Permission::EventsRegistrationView, Permission::MembersPersonView]);
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/registrations', ['personId' => $member->public_id, 'reason' => 'A helper.', 'withoutCharge' => true, 'pricingLevelId' => $this->levelIds($session)['Regular']], [...$admin, 'Idempotency-Key' => 'admin-'.$this->unknownId()->value])->assertStatus(201);
        $registration = $this->stored(Registration::class)->where('session_id', $session->id)->where('person_id', $member->id)->sole();

        $this->callOperation('GET', '/api/v1/registrations/'.$registration->public_id, headers: $admin)->assertStatus(200)->assertJsonPath('materialsFeeKeptFrom', null);
    }

    /**
     * A session of an event of two levels that keeps the materials fee, or does not: Regular, a member's 20.00
     * with a fee of 5.00, and Twin, the same, every line untaxed, starting in ten days, with a cancellation
     * fee of FEE percent after its deadline.
     *
     * @param  int  $hours  Until how many hours before the start a cancel gives back everything.
     * @param  bool  $keeps  Whether a cancel after that keeps the materials fee.
     */
    private function keeping(int $hours, bool $keeps = true): Session
    {
        $session = $this->leveledSession([['Regular', 2000, 3000, 500], ['Twin', 2000, 3000, 500]]);
        $this->byHand($session, ['cancel_hours_before' => $hours, 'cancellation_fee_percent' => self::FEE]);
        $this->byHand($this->programOf($session), ['keeps_materials_fee' => $keeps]);
        $untaxed = $this->app->make(PricingFixture::class)->taxClass(taxed: false);
        foreach ($this->stored(PricingLevel::class)->where('program_id', $session->program_id)->get() as $level) {
            $this->byHand($level, ['seat_tax_class_key' => $untaxed->key, 'materials_fee_tax_class_key' => $untaxed->key]);
        }

        return $session;
    }

    /**
     * A member registered at the Regular level of such a session with their saved method, the charge settled.
     *
     * @param  int  $hours  Until how many hours before the start a cancel gives back everything.
     * @param  bool  $keeps  Whether a cancel after that keeps the materials fee.
     * @return array{0: Registration, 1: array<string, string>, 2: Session, 3: Person} The registration, the member's headers, the session and the member.
     */
    private function paidByCard(int $hours, bool $keeps = true): array
    {
        $session = $this->keeping($hours, $keeps);
        $member = $this->member();
        $this->registerWith($member, $session, null, ['pricingLevelIds' => [$this->levelIds($session)['Regular']]])->assertStatus(201);
        $this->work();
        $registration = $this->stored(Registration::class)->where('session_id', $session->id)->where('person_id', $member->id)->sole();

        return [$registration, $this->signedIn(person: $member)[1], $session, $member];
    }
}
