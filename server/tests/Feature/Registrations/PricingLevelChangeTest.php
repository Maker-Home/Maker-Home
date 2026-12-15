<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Notifications\Notifier;
use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\ReauthenticationVerifier;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Models\Ledger\Credit;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\Pricing\DiscountRedemption;
use App\Models\Registrations\PricingLevelChangeCharge;
use App\Models\Registrations\Registration;
use App\Models\Sessions\PricingLevel;
use App\Models\Sessions\Session;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Pricing\PricingQuotes;
use App\Services\Programs\Programs;
use App\Services\Registrations\RegistrationNotices;
use App\Services\Registrations\RegistrationReader;
use App\Support\Ledger\NewPayment;
use App\Support\Memberships\Money;
use App\Support\Payments\ChargeFailureWords;
use App\Support\Purchases\PurchasesSettings;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Refusal;
use App\Support\Sessions\SeatsTaken;
use App\Support\Sessions\SessionTermsSettings;
use Database\Fixtures\PricingFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Api\ScriptedReauthentications;
use Tests\Support\SignInPages\RecordingNotifier;

/**
 * Changing the pricing level of a registration (docs/design.md EVT-44, W-134), a payments path tested
 * whole: a change that costs the same changes at once; one that costs less changes at once and gives the
 * difference back to the card, or as credit where it was paid in cash; one that costs more answers a
 * purchase of the difference, holds a seat of the new level while it is open, and changes the registration
 * only once it is paid, so a failed payment leaves it as it was and nothing is owed. A repeat with the same
 * key does nothing twice. The discount code the registration was priced with is worked again on the new
 * prices. A person changes until the time the event sets, or the organization's setting where it states no
 * time, and not where it allows none; an admin and an
 * instructor of the class change it after that, until attendance is submitted, and the person is told who
 * changed it. Each refusal leaves the registration as it was, and another person's registration is answered
 * as one that does not exist.
 */
final class PricingLevelChangeTest extends WalkInsTestCase
{
    /** The path's verb. */
    private const string VERB = '/changePricingLevel';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // The price quote of the server, so each line is priced as registering prices it.
        $this->swap(PriceQuotes::class, $this->app->make(PricingQuotes::class));
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::PublicWriting), 1000);
        $this->settings->set(PurchasesSettings::OPEN_PER_ADDRESS, 1000);
    }

    public function test_a_change_that_costs_the_same_changes_at_once_and_the_read_says_until_when_and_what_each_level_costs(): void
    {
        [$session, $ids, $member, $registration, $as] = $this->registered();
        $told = $this->noticesFor($registration->public_id);

        $read = $this->callOperation('GET', '/api/v1/registrations/'.$registration->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('mayChangePricingLevel', true)->assertJsonPath('pricingLevel.name', 'Regular');
        $this->assertNotNull($read->json('pricingLevelChangeUntil'));
        $options = array_column((array) $read->json('pricingLevelChanges'), null, 'pricingLevelId');
        $this->assertSame([null, null], [$options[$ids['Twin']]['cost'], $options[$ids['Twin']]['givenBack']]);
        $this->assertSame(500, $options[$ids['Basic']]['givenBack']['amount']);
        $this->assertSame(2000, $options[$ids['Kit']]['cost']['amount']);
        $this->assertArrayNotHasKey($ids['Regular'], $options, 'Its own level is not offered.');

        $this->change($registration, $ids['Twin'], $as)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('registration.pricingLevel.name', 'Twin')->assertJsonPath('purchase', null)->assertJsonPath('givenBack', null);

        $this->assertSame($this->keyOf($ids['Twin']), $this->stored(Registration::class)->whereKey($registration->id)->sole()->pricing_level_id);
        $this->assertSame($told, $this->noticesFor($registration->public_id), 'A person\'s own change tells them nothing.');
        $this->assertSame(0, $this->owedBy($member));
    }

    public function test_a_cheaper_level_gives_the_difference_back_to_the_card_once_however_often_it_is_sent(): void
    {
        [, $ids, $member, $registration, $as] = $this->registered();
        $key = ['Idempotency-Key' => 'change-'.$this->unknownId()->value];

        $first = $this->change($registration, $ids['Basic'], $as, $key)->assertStatus(200)
            ->assertJsonPath('registration.pricingLevel.name', 'Basic')->assertJsonPath('givenBack.amount', 500)->assertJsonPath('heldAsCredit', null);
        $second = $this->callOperation('POST', '/api/v1/registrations/'.$registration->public_id.self::VERB, ['pricingLevelId' => $ids['Basic']], [...$as, ...$key, 'If-Match' => (string) $first->json('registration.etag')]);

        $this->assertSame($first->json('givenBack'), $second->json('givenBack'));
        $this->assertSame(1, $this->stored(RefundOrder::class)->where('person_id', $member->id)->count(), 'One refund, however often it is sent.');
        $this->assertSame(500, $this->stored(RefundOrder::class)->where('person_id', $member->id)->sole()->amount);
        $this->assertSame(0, $this->stored(Credit::class)->where('payer_person_id', $member->id)->count());
        $this->work();
        $this->assertSame(2000, $this->standingOf($registration), 'Its lines stand at the new level\'s price once the refund is made.');
    }

    public function test_a_cheaper_level_paid_in_cash_gives_the_difference_back_as_credit_to_spend(): void
    {
        $session = $this->levels();
        $ids = $this->levelIds($session);
        $member = $this->member();
        [, $admin] = $this->signedIn([Permission::EventsRegistrationCreate, Permission::MembersPersonView]);
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/registrations', ['personId' => $member->public_id, 'reason' => 'At the desk.', 'withoutCharge' => false, 'pricingLevelId' => $ids['Regular']], [...$admin, 'Idempotency-Key' => 'admin-'.$this->unknownId()->value])->assertStatus(201);
        $registration = $this->stored(Registration::class)->where('session_id', $session->id)->where('person_id', $member->id)->sole();
        $cash = DB::transaction(fn (): Payment|Refusal => $this->app->make(Ledger::class)->recordPayment(new NewPayment($member, new Money(2500, self::CURRENCY), LedgerPaymentMethod::Cash, 'cash.'.$this->unknownId()->value, $this->ledgerRows->day(0), $this->app->make(RegistrationReader::class)->linesOf($registration), recordedBy: $this->people->person())));
        $this->assertInstanceOf(Payment::class, $cash);
        $this->byHand($this->programOf($session), ['pricing_level_change_hours_before' => 24]);

        $this->change($registration, $ids['Basic'], $this->signedIn(person: $member)[1])->assertStatus(200)
            ->assertJsonPath('heldAsCredit.amount', 500)->assertJsonPath('givenBack', null);

        $credit = $this->stored(Credit::class)->where('payer_person_id', $member->id)->sole();
        $this->assertSame([500, $cash->id], [$credit->amount, $credit->from_payment_id]);
        $this->assertSame(0, $this->stored(RefundOrder::class)->where('payment_id', $cash->id)->count(), 'Nothing is ordered of cash.');
    }

    public function test_a_dearer_level_is_paid_first_holding_its_seat_and_the_registration_changes_only_once_paid(): void
    {
        [$session, $ids, $member, $registration, $as] = $this->registered(kitSeats: 1);

        $opened = $this->change($registration, $ids['Kit'], $as)->assertStatus(200)
            ->assertJsonPath('registration.pricingLevel.name', 'Regular')->assertJsonPath('purchase.purchase.price.total.amount', 2000);
        $purchaseId = (string) $opened->json('purchase.purchase.id');
        $this->assertSame('Change of option: Materials for Sample kit class (Kit)', $opened->json('purchase.purchase.price.lines.0.words'));
        $this->assertSame(1, $this->app->make(SeatsTaken::class)->ofLevels([$session->id])[$session->id][$this->keyOf($ids['Kit'])] ?? 0, 'The open purchase holds the new level\'s seat.');
        $this->assertSame($this->keyOf($ids['Regular']), $this->stored(Registration::class)->whereKey($registration->id)->sole()->pricing_level_id, 'Nothing changes before it is paid.');

        $this->pay($purchaseId, (string) $opened->json('purchase.secret'), headers: $as);

        $stored = $this->stored(Registration::class)->whereKey($registration->id)->sole();
        $this->assertSame($this->keyOf($ids['Kit']), $stored->pricing_level_id);
        $this->assertSame(4500, $this->standingOf($registration), 'The seat, its first fee and the difference, all paid.');
        $this->assertSame(0, $this->owedBy($member), 'Nothing is owed.');
        $this->assertSame(1, $this->app->make(SeatsTaken::class)->ofLevels([$session->id])[$session->id][$this->keyOf($ids['Kit'])] ?? 0, 'The seat is the registration\'s now, and held by nothing more.');
    }

    public function test_a_failed_payment_of_the_difference_leaves_the_registration_as_it_was_and_nothing_owed(): void
    {
        [, $ids, $member, $registration, $as] = $this->registered();
        $opened = $this->change($registration, $ids['Kit'], $as)->assertStatus(200);

        $this->pay((string) $opened->json('purchase.purchase.id'), (string) $opened->json('purchase.secret'), 'declined', $as);

        $this->assertSame($this->keyOf($ids['Regular']), $this->stored(Registration::class)->whereKey($registration->id)->sole()->pricing_level_id);
        $this->assertSame(2500, $this->standingOf($registration));
        $this->assertSame(0, $this->owedBy($member));
    }

    public function test_the_discount_the_registration_took_is_worked_again_on_the_new_prices(): void
    {
        $session = $this->levels();
        $ids = $this->levelIds($session);
        $member = $this->member();
        $code = $this->app->make(PricingFixture::class)->shareCode(500000);
        $this->registerWith($member, $session, null, ['pricingLevelIds' => [$ids['Regular']], 'code' => $code->code])->assertStatus(201);
        $this->work();
        $registration = $this->stored(Registration::class)->where('session_id', $session->id)->where('person_id', $member->id)->sole();
        $this->byHand($this->programOf($session), ['pricing_level_change_hours_before' => 24]);
        $as = $this->signedIn(person: $member)[1];
        $this->assertSame(1250, $this->standingOf($registration), 'Half of the seat and of its fee.');

        $this->change($registration, $ids['Kit'], $as)->assertStatus(200)->assertJsonPath('purchase.purchase.price.total.amount', 1000);
    }

    public function test_a_holders_price_is_worked_on_the_new_level_by_the_person_registered_and_comes_off_once(): void
    {
        $session = $this->levels();
        $ids = $this->levelIds($session);
        $member = $this->member();
        $pricing = $this->app->make(PricingFixture::class);
        $type = $pricing->affiliationType();
        $pricing->affiliationDiscount($type, 500000);
        $pricing->recordAffiliation($member, $type, $this->people->withSignIn());
        $this->registerWith($member, $session, null, ['pricingLevelIds' => [$ids['Regular']]])->assertStatus(201);
        $this->work();
        $registration = $this->stored(Registration::class)->where('session_id', $session->id)->where('person_id', $member->id)->sole();
        $this->assertSame(1250, $this->standingOf($registration), 'Half of the seat and of its fee, for a holder.');

        // The difference is of the holder's price, and the discount does not come off it again.
        $this->change($registration, $ids['Kit'], $this->signedIn(person: $member)[1])->assertStatus(200)->assertJsonPath('purchase.purchase.price.total.amount', 1000);
    }

    public function test_a_smaller_typed_code_leaves_the_holders_price_and_is_not_claimed_and_the_change_keeps_it(): void
    {
        $session = $this->levels();
        $ids = $this->levelIds($session);
        $member = $this->member();
        $pricing = $this->app->make(PricingFixture::class);
        $type = $pricing->affiliationType();
        $pricing->affiliationDiscount($type, 500000);
        $pricing->recordAffiliation($member, $type, $this->people->withSignIn());
        $code = $pricing->shareCode(250000);
        $this->registerWith($member, $session, null, ['pricingLevelIds' => [$ids['Regular']], 'code' => $code->code])->assertStatus(201);
        $this->work();
        $registration = $this->stored(Registration::class)->where('session_id', $session->id)->where('person_id', $member->id)->sole();

        $this->assertSame(1250, $this->standingOf($registration));
        $this->assertSame(0, $this->stored(DiscountRedemption::class)->where('discount_code_id', $code->id)->count(), 'The code took less off, so it is not claimed.');
        $this->change($registration, $ids['Kit'], $this->signedIn(person: $member)[1])->assertStatus(200)->assertJsonPath('purchase.purchase.price.total.amount', 1000);
    }

    public function test_a_person_changes_until_the_time_the_event_sets_and_not_where_it_sets_none(): void
    {
        [$session, $ids, , $registration, $as] = $this->registered();

        $this->byHand($this->programOf($session), ['pricing_level_change_hours_before' => null]);
        $refused = $this->change($registration, $ids['Twin'], $as)->assertStatus(409)->assertJsonPath('error.code', 'pricingLevelChangeNotAllowed');
        $this->assertSame('This event doesn\'t allow changes.', $refused->json('error.message'));
        $this->callOperation('GET', '/api/v1/registrations/'.$registration->public_id, headers: $as)->assertJsonPath('mayChangePricingLevel', false)->assertJsonPath('pricingLevelChanges', null);

        $this->byHand($this->programOf($session), ['pricing_level_change_hours_before' => 24 * 20]);
        $closed = $this->change($registration, $ids['Twin'], $as)->assertStatus(409)->assertJsonPath('error.code', 'pricingLevelChangeClosed');
        $this->assertStringStartsWith('You can\'t change this after ', (string) $closed->json('error.message'));
        $this->assertSame($this->keyOf($ids['Regular']), $this->stored(Registration::class)->whereKey($registration->id)->sole()->pricing_level_id);
    }

    public function test_an_event_that_states_no_hours_follows_the_setting_and_one_that_allows_none_or_states_its_own_does_not(): void
    {
        [$session, $ids, , $registration, $as] = $this->registered();
        $may = fn (): mixed => $this->callOperation('GET', '/api/v1/registrations/'.$registration->public_id, headers: $as)->json('mayChangePricingLevel');

        $this->byHand($this->programOf($session), ['pricing_level_change_hours_before' => null]);
        $this->settings->set(SessionTermsSettings::PRICING_LEVEL_CHANGE_HOURS_BEFORE, 24);
        $this->assertTrue($may(), 'It follows the setting.');

        $this->byHand($this->programOf($session), ['pricing_level_change_allowed' => false]);
        $this->assertFalse($may(), 'It allows none, whatever the setting.');
        $this->change($registration, $ids['Twin'], $as)->assertStatus(409)->assertJsonPath('error.code', 'pricingLevelChangeNotAllowed');

        $this->byHand($this->programOf($session), ['pricing_level_change_allowed' => true, 'pricing_level_change_hours_before' => 24 * 20]);
        $this->assertFalse($may(), 'Its own hours stand over the setting.');
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertJsonPath('pricingLevelChangeHoursBefore', 24 * 20)->assertJsonPath('pricingLevelChangeAllowed', true);
    }

    public function test_a_program_states_that_it_allows_no_change_and_hours_sent_with_that_are_refused(): void
    {
        [, $manager] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramEdit, Permission::EventsProgramView]);
        $level = fn (string $name): array => ['name' => $name, 'memberPrice' => ['amount' => 2000, 'currency' => self::CURRENCY]];
        $body = ['type' => 'class', 'name' => 'Sample kit program '.bin2hex(random_bytes(3)), 'pricingLevels' => [$level('Regular'), $level('Twin')], 'pricingLevelChangeAllowed' => false];
        $this->callOperation('POST', '/api/v1/programs', [...$body, 'pricingLevelChangeHoursBefore' => 48], [...$manager, 'Idempotency-Key' => 'program-'.$this->unknownId()->value])
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['pricingLevelChangeHoursBefore']]]);
        $made = $this->callOperation('POST', '/api/v1/programs', $body, [...$manager, 'Idempotency-Key' => 'program-'.$this->unknownId()->value])
            ->assertStatus(201)->assertJsonPath('pricingLevelChangeAllowed', false)->assertJsonMissingPath('pricingLevelChangeHoursBefore');

        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$made->json('id'), ['pricingLevelChangeHoursBefore' => 12], $manager)
            ->assertStatus(200)->assertJsonPath('pricingLevelChangeAllowed', true)->assertJsonPath('pricingLevelChangeHoursBefore', 12);
    }

    public function test_an_admin_and_an_instructor_change_it_after_the_time_until_attendance_is_submitted_and_the_person_is_told(): void
    {
        [, $manager] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramEdit, Permission::EventsProgramView]);
        $level = fn (string $name, int $fee): array => ['name' => $name, 'memberPrice' => ['amount' => 2000, 'currency' => self::CURRENCY], 'nonmemberPrice' => ['amount' => 3000, 'currency' => self::CURRENCY], 'materialsFee' => ['amount' => $fee, 'currency' => self::CURRENCY]];
        $made = $this->callOperation('POST', '/api/v1/programs', ['type' => 'class', 'name' => 'Sample kit program '.bin2hex(random_bytes(3)), 'pricingLevels' => [$level('Regular', 500), $level('Twin', 500)], 'pricingLevelChangeHoursBefore' => 48], [...$manager, 'Idempotency-Key' => 'program-'.$this->unknownId()->value])
            ->assertStatus(201)->assertJsonPath('pricingLevelChangeHoursBefore', 48);
        $programId = (string) $made->json('id');
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$programId, ['pricingLevelChangeHoursBefore' => null], $manager)->assertStatus(200)->assertJsonPath('pricingLevelChangeHoursBefore', null);
        $program = $this->app->make(Programs::class)->find($programId);
        $this->assertNotNull($program);
        $session = $this->sessions->twoPriceClass($this->ground->area(), $this->category, $program, $this->at(10));
        $ids = DB::table('pricing_levels')->where('program_id', $program->key)->pluck('public_id', 'name')->all();
        $member = $this->member();
        $this->registerWith($member, $session, null, ['pricingLevelIds' => [$ids['Regular']]])->assertStatus(201);
        $this->work();
        $registration = $this->stored(Registration::class)->where('session_id', $session->id)->where('person_id', $member->id)->sole();
        $this->change($registration, $ids['Twin'], $this->signedIn(person: $member)[1])->assertStatus(409)->assertJsonPath('error.code', 'pricingLevelChangeNotAllowed')
            ->assertJsonPath('error.message', 'This class doesn\'t allow changes.');
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);
        [, $teaching] = $this->signedIn(person: $teacher);
        [, $admin] = $this->signedIn([Permission::EventsRegistrationChangePricingLevel, Permission::EventsRegistrationView, Permission::MembersPersonView]);

        $byTeacher = $this->change($registration, $ids['Twin'], $teaching);
        $this->assertSame(200, $byTeacher->getStatusCode(), (string) $byTeacher->getContent());
        $byTeacher->assertJsonPath('registration.pricingLevel.name', 'Twin');
        $this->assertContains(RegistrationNotices::LEVEL_CHANGED, $this->noticesFor($registration->public_id), 'The person is told.');
        $this->change($registration, $ids['Regular'], $admin)->assertStatus(200)->assertJsonPath('registration.pricingLevel.name', 'Regular');
        $this->callOperation('GET', '/api/v1/registrations/'.$registration->public_id, headers: $admin)->assertJsonPath('mayChangePricingLevel', true);

        $this->byHand($session, ['attendance_submitted_at' => now()]);
        $this->change($registration, $ids['Twin'], $admin)->assertStatus(409)->assertJsonPath('error.code', 'attendanceSubmitted');
        $this->change($registration, $ids['Twin'], $teaching)->assertStatus(409)->assertJsonPath('error.code', 'attendanceSubmitted');
        $this->assertSame(0, $this->owedBy($member));
    }

    public function test_the_same_level_a_level_not_offered_a_sold_out_level_and_a_canceled_registration_are_refused(): void
    {
        [$session, $ids, , $registration, $as] = $this->registered(kitSeats: 1);
        $other = $this->member();
        $this->registerWith($other, $session, null, ['pricingLevelIds' => [$ids['Kit']]])->assertStatus(201);

        $this->change($registration, $ids['Regular'], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['pricingLevelId']]]);
        $this->change($registration, $this->unknownId()->value, $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $soldOut = $this->change($registration, $ids['Kit'], $as);
        $this->assertSame(409, $soldOut->getStatusCode(), (string) $soldOut->getContent());
        $this->assertSame('That option is sold out. Choose another.', $soldOut->json('error.message'));
        $this->assertTrue(array_column((array) $this->callOperation('GET', '/api/v1/registrations/'.$registration->public_id, headers: $as)->json('pricingLevelChanges'), 'soldOut', 'pricingLevelId')[$ids['Kit']]);

        $this->callOperationFromRead('POST', '/api/v1/registrations/'.$registration->public_id.'/cancel', [], $as)->assertStatus(200);
        $this->change($registration, $ids['Twin'], $as)->assertStatus(422)->assertJsonPath('error.code', 'registrationNotValid');
    }

    public function test_a_change_is_refused_while_the_payment_for_the_registration_is_going_through(): void
    {
        $session = $this->levels();
        $ids = $this->levelIds($session);
        $member = $this->member('pending');
        $this->registerWith($member, $session, null, ['pricingLevelIds' => [$ids['Regular']]])->assertStatus(201);
        $registration = $this->stored(Registration::class)->where('session_id', $session->id)->where('person_id', $member->id)->sole();

        $this->change($registration, $ids['Twin'], $this->signedIn(person: $member)[1])->assertStatus(409)->assertJsonPath('error.code', 'paymentUnderWay');

        $this->assertSame($this->keyOf($ids['Regular']), $this->stored(Registration::class)->whereKey($registration->id)->sole()->pricing_level_id);
    }

    public function test_another_persons_registration_is_answered_as_one_that_does_not_exist(): void
    {
        [, $ids, , $registration] = $this->registered();
        $stranger = $this->member();
        $as = $this->signedIn(person: $stranger)[1];

        $refused = $this->callOperation('POST', '/api/v1/registrations/'.$registration->public_id.self::VERB, ['pricingLevelId' => $ids['Twin']], [...$as, 'Idempotency-Key' => 'change-'.$this->unknownId()->value, 'If-Match' => '"x"']);
        $nobody = $this->callOperation('POST', '/api/v1/registrations/'.$this->unknownId()->value.self::VERB, ['pricingLevelId' => $ids['Twin']], [...$as, 'Idempotency-Key' => 'change-'.$this->unknownId()->value, 'If-Match' => '"x"']);

        $this->assertSame([$nobody->getStatusCode(), $nobody->json('error.code')], [$refused->getStatusCode(), $refused->json('error.code')]);
    }

    public function test_a_dearer_level_paid_with_the_saved_method_holds_its_seat_until_the_charge_succeeds_and_a_second_press_charges_nothing_more(): void
    {
        [$session, $ids, $member, $registration, $as] = $this->registered(kitSeats: 1);
        $options = array_column((array) $this->callOperation('GET', '/api/v1/registrations/'.$registration->public_id, headers: $as)->json('pricingLevelChanges'), null, 'pricingLevelId');
        $this->assertSame(2000, $options[$ids['Kit']]['amountDue']['amount'], 'What the saved method is charged, said before the press.');
        $key = ['Idempotency-Key' => 'saved-'.$this->unknownId()->value];

        $first = $this->changeWith($registration, $ids['Kit'], $as, 2000, $key)->assertStatus(200)
            ->assertJsonPath('registration.pricingLevel.name', 'Regular')->assertJsonPath('purchase', null)->assertJsonPath('charge.amount.amount', 2000);
        $again = $this->callOperation('POST', '/api/v1/registrations/'.$registration->public_id.self::VERB, ['pricingLevelId' => $ids['Kit'], 'expectedTotal' => ['amount' => 2000, 'currency' => self::CURRENCY]], [...$as, ...$key, 'If-Match' => (string) $first->json('registration.etag')]);

        $this->assertSame($first->json('charge.id'), $again->json('charge.id'), 'A repeat answers the first charge.');
        $this->assertSame(1, $this->stored(PricingLevelChangeCharge::class)->where('registration_id', $registration->id)->count());
        $this->assertSame(1, $this->app->make(SeatsTaken::class)->ofLevels([$session->id])[$session->id][$this->keyOf($ids['Kit'])] ?? 0, 'The charge not settled holds the new level\'s seat.');
        $this->changeWith($registration, $ids['Kit'], $as, 2000)->assertStatus(409)->assertJsonPath('error.code', 'paymentUnderWay');
        $this->callOperationFromRead('POST', '/api/v1/registrations/'.$registration->public_id.'/cancel', [], $as)->assertStatus(409)->assertJsonPath('error.code', 'paymentUnderWay');
        $this->assertSame($this->keyOf($ids['Regular']), $this->stored(Registration::class)->whereKey($registration->id)->sole()->pricing_level_id, 'Nothing changes before the charge succeeds.');

        $this->work();

        $this->assertSame($this->keyOf($ids['Kit']), $this->stored(Registration::class)->whereKey($registration->id)->sole()->pricing_level_id);
        $this->assertSame(4500, $this->standingOf($registration), 'The seat, its first fee and the difference, all paid.');
        $this->assertSame(0, $this->owedBy($member));
        $this->assertSame(1, $this->app->make(SeatsTaken::class)->ofLevels([$session->id])[$session->id][$this->keyOf($ids['Kit'])] ?? 0, 'The seat is the registration\'s now, and held by nothing more.');
    }

    public function test_a_failed_charge_of_the_saved_method_leaves_the_registration_at_its_level_lets_the_seat_go_and_leaves_nothing_owed(): void
    {
        $session = $this->levels(kitSeats: 1);
        $ids = $this->levelIds($session);
        $member = $this->member('declined');
        [, $admin] = $this->signedIn([Permission::EventsRegistrationCreate, Permission::MembersPersonView]);
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/registrations', ['personId' => $member->public_id, 'reason' => 'At the desk.', 'withoutCharge' => false, 'pricingLevelId' => $ids['Regular']], [...$admin, 'Idempotency-Key' => 'admin-'.$this->unknownId()->value])->assertStatus(201);
        $registration = $this->stored(Registration::class)->where('session_id', $session->id)->where('person_id', $member->id)->sole();
        DB::transaction(fn (): Payment|Refusal => $this->app->make(Ledger::class)->recordPayment(new NewPayment($member, new Money(2500, self::CURRENCY), LedgerPaymentMethod::Cash, 'cash.'.$this->unknownId()->value, $this->ledgerRows->day(0), $this->app->make(RegistrationReader::class)->linesOf($registration), recordedBy: $this->people->person())));
        $as = $this->signedIn(person: $member)[1];

        $this->changeWith($registration, $ids['Kit'], $as, 2000)->assertStatus(200)->assertJsonPath('charge.amount.amount', 2000);
        $this->work();

        $this->assertSame($this->keyOf($ids['Regular']), $this->stored(Registration::class)->whereKey($registration->id)->sole()->pricing_level_id);
        $this->assertSame(2500, $this->standingOf($registration), 'The difference\'s invoice is voided.');
        $this->assertSame(0, $this->owedBy($member), 'Nothing is owed.');
        $this->assertSame(0, $this->app->make(SeatsTaken::class)->ofLevels([$session->id])[$session->id][$this->keyOf($ids['Kit'])] ?? 0, 'The held seat is let go.');
    }

    public function test_a_failed_charge_of_the_saved_method_tells_the_payer_why_once_and_that_nothing_changed(): void
    {
        $session = $this->levels(kitSeats: 1);
        $ids = $this->levelIds($session);
        $member = $this->member('declined');
        [, $admin] = $this->signedIn([Permission::EventsRegistrationCreate, Permission::MembersPersonView]);
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/registrations', ['personId' => $member->public_id, 'reason' => 'At the desk.', 'withoutCharge' => false, 'pricingLevelId' => $ids['Regular']], [...$admin, 'Idempotency-Key' => 'admin-'.$this->unknownId()->value])->assertStatus(201);
        $registration = $this->stored(Registration::class)->where('session_id', $session->id)->where('person_id', $member->id)->sole();
        DB::transaction(fn (): Payment|Refusal => $this->app->make(Ledger::class)->recordPayment(new NewPayment($member, new Money(2500, self::CURRENCY), LedgerPaymentMethod::Cash, 'cash.'.$this->unknownId()->value, $this->ledgerRows->day(0), $this->app->make(RegistrationReader::class)->linesOf($registration), recordedBy: $this->people->person())));
        $as = $this->signedIn(person: $member)[1];
        $other = $this->registered()[3];
        $notifier = new RecordingNotifier;
        $this->swap(Notifier::class, $notifier);

        $this->changeWith($registration, $ids['Kit'], $as, 2000)->assertStatus(200);
        $this->work();

        $change = $this->stored(PricingLevelChangeCharge::class)->where('registration_id', $registration->id)->sole();
        $this->assertSame([RegistrationNotices::LEVEL_CHANGE_FAILED], array_values(array_filter($this->noticesFor($registration->public_id), static fn (string $key): bool => $key === RegistrationNotices::LEVEL_CHANGE_FAILED)), 'The payer is told, once.');
        $notices = $this->app->make(RegistrationNotices::class);
        $this->assertFalse($notices->send(RegistrationNotices::LEVEL_CHANGE_FAILED, $other->public_id, $change->public_id), 'Another registration is told nothing of it.');
        $this->assertFalse($notices->send(RegistrationNotices::LEVEL_CHANGE_FAILED, $registration->public_id, $this->unknownId()->value));
        $this->assertTrue($notices->send(RegistrationNotices::LEVEL_CHANGE_FAILED, $registration->public_id, $change->public_id));
        $notices->send(RegistrationNotices::LEVEL_CHANGE_FAILED, $registration->public_id, $change->public_id);

        $told = array_values(array_filter($notifier->sent, static fn (array $sent): bool => $sent['key'] === RegistrationNotices::LEVEL_CHANGE_FAILED));
        $this->assertCount(2, $told);
        $this->assertSame($told[0]['origin'], $told[1]['origin'], 'The notifier sends one origin once, so a second send of one change tells nobody twice.');
        $this->assertSame($member->id, $told[0]['target']->recipient->person?->id);
        $this->assertSame(['Kit', ChargeFailureWords::of($this->stored(Charge::class)->whereKey($change->charge_id)->sole())], [$told[0]['target']->parameters['level'], $told[0]['target']->parameters['why']]);
    }

    public function test_the_saved_method_is_charged_only_the_amount_shown_the_payers_credit_taken_off(): void
    {
        [, $ids, $member, $registration, $as] = $this->registered();
        $this->changeWith($registration, $ids['Kit'], $as, 1999)->assertStatus(409)->assertJsonPath('error.code', 'priceChanged')->assertJsonPath('error.total.amount', 2000);
        $this->assertSame(0, $this->stored(PricingLevelChangeCharge::class)->where('registration_id', $registration->id)->count(), 'Nothing is written.');
        $this->changeWith($registration, $ids['Twin'], $as, 100)->assertStatus(409)->assertJsonPath('error.code', 'priceChanged');
        $this->assertSame($this->keyOf($ids['Regular']), $this->stored(Registration::class)->whereKey($registration->id)->sole()->pricing_level_id);

        $this->assertInstanceOf(Credit::class, DB::transaction(fn (): Credit|Refusal => $this->app->make(Ledger::class)->giveCredit($member, new Money(500, self::CURRENCY), 'A goodwill credit.')));
        $options = array_column((array) $this->callOperation('GET', '/api/v1/registrations/'.$registration->public_id, headers: $as)->json('pricingLevelChanges'), null, 'pricingLevelId');
        $this->assertSame(1500, $options[$ids['Kit']]['amountDue']['amount']);
        $this->changeWith($registration, $ids['Kit'], $as, 1500)->assertStatus(200)->assertJsonPath('charge.amount.amount', 1500);
        $this->work();
        $this->assertSame($this->keyOf($ids['Kit']), $this->stored(Registration::class)->whereKey($registration->id)->sole()->pricing_level_id);
    }

    public function test_an_admin_charges_the_payers_saved_method_only_with_the_permission_to_charge_and_a_recent_reauthentication(): void
    {
        $reauthentications = new ScriptedReauthentications;
        $this->swap(ReauthenticationVerifier::class, $reauthentications);
        [, $ids, $member, $registration] = $this->registered();
        [, $changer] = $this->signedIn([Permission::EventsRegistrationChangePricingLevel, Permission::EventsRegistrationView, Permission::MembersPersonView]);
        [$treasurer, $charger] = $this->signedIn([Permission::EventsRegistrationChangePricingLevel, Permission::EventsRegistrationView, Permission::MembersPersonView, Permission::MoneyInvoicePay, Permission::EventsRegistrationCreate]);

        $this->changeWith($registration, $ids['Kit'], $changer, 2000)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->changeWith($registration, $ids['Kit'], $charger, 2000)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->assertSame(0, $this->stored(PricingLevelChangeCharge::class)->where('registration_id', $registration->id)->count());
        $this->changeWith($registration, $ids['Kit'], $changer)->assertStatus(200)->assertJsonPath('charge', null)->assertJsonPath('purchase.purchase.price.total.amount', 2000);

        $reauthentications->given = true;
        $this->changeWith($registration, $ids['Kit'], $charger, 2000)->assertStatus(200)->assertJsonPath('purchase', null);
        $change = $this->stored(PricingLevelChangeCharge::class)->where('registration_id', $registration->id)->sole();
        $this->assertSame($treasurer->id, $this->stored(Charge::class)->whereKey($change->charge_id)->sole()->ordered_by_person_id, 'The charge is recorded under the admin.');
        $this->work();

        $this->assertSame($this->keyOf($ids['Kit']), $this->stored(Registration::class)->whereKey($registration->id)->sole()->pricing_level_id);
        $this->assertContains(RegistrationNotices::LEVEL_CHANGED, $this->noticesFor($registration->public_id), 'The person is told.');
        $this->assertSame(0, $this->owedBy($member));
    }

    /**
     * A session of four levels, a person changing their own until a day before it starts: Regular, a member's
     * 20.00 with a fee of 5.00; Twin, the same; Basic, with no fee; Kit, with a fee of 25.00 and the number given.
     *
     * @param  ?int  $kitSeats  The most of the Kit level; null for none.
     */
    private function levels(?int $kitSeats = null): Session
    {
        $session = $this->leveledSession([['Regular', 2000, 3000, 500], ['Twin', 2000, 3000, 500], ['Basic', 2000, 3000, null], ['Kit', 2000, 3000, 2500, $kitSeats]]);
        $this->byHand($this->programOf($session), ['pricing_level_change_hours_before' => 24]);
        // Every line in a class with no tax, whatever the usual classes of the run hold, so the amounts are the prices.
        $untaxed = $this->app->make(PricingFixture::class)->taxClass(taxed: false);
        foreach ($this->stored(PricingLevel::class)->where('program_id', $session->program_id)->get() as $level) {
            $this->byHand($level, ['seat_tax_class_key' => $untaxed->key, 'materials_fee_tax_class_key' => $untaxed->key]);
        }

        return $session;
    }

    /**
     * A member registered at the Regular level with their saved method, the charge settled.
     *
     * @param  ?int  $kitSeats  The most of the Kit level; null for none.
     * @return array{0: Session, 1: array<string, string>, 2: Person, 3: Registration, 4: array<string, string>} The session, its levels' ids by name, the member, the registration and the member's headers.
     */
    private function registered(?int $kitSeats = null): array
    {
        $session = $this->levels($kitSeats);
        $ids = $this->levelIds($session);
        $member = $this->member();
        $this->registerWith($member, $session, null, ['pricingLevelIds' => [$ids['Regular']]])->assertStatus(201);
        $this->work();
        $registration = $this->stored(Registration::class)->where('session_id', $session->id)->where('person_id', $member->id)->sole();
        $this->assertNotNull($registration->confirmed_at);

        return [$session, $ids, $member, $registration, $this->signedIn(person: $member)[1]];
    }

    /**
     * Change a registration's level through the operation, as a client that read it first.
     *
     * @param  Registration  $registration  The registration.
     * @param  string  $levelId  The level's public id.
     * @param  array<string, string>  $as  Who calls.
     * @param  array<string, string>  $key  The idempotency key's header; a new one where none.
     * @return TestResponse<Response>
     */
    private function change(Registration $registration, string $levelId, array $as, array $key = []): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/registrations/'.$registration->public_id.self::VERB, ['pricingLevelId' => $levelId], [...$as, ...($key === [] ? ['Idempotency-Key' => 'change-'.$this->unknownId()->value] : $key)]);
    }

    /**
     * Change a registration's level paying with the saved method, as a client that read it first.
     *
     * @param  Registration  $registration  The registration.
     * @param  string  $levelId  The level's public id.
     * @param  array<string, string>  $as  Who calls.
     * @param  ?int  $shown  The amount shown, sent as expectedTotal; null to send none.
     * @param  array<string, string>  $key  The idempotency key's header; a new one where none.
     * @return TestResponse<Response>
     */
    private function changeWith(Registration $registration, string $levelId, array $as, ?int $shown = null, array $key = []): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/registrations/'.$registration->public_id.self::VERB, ['pricingLevelId' => $levelId, ...($shown === null ? [] : ['expectedTotal' => ['amount' => $shown, 'currency' => self::CURRENCY]])], [...$as, ...($key === [] ? ['Idempotency-Key' => 'change-'.$this->unknownId()->value] : $key)]);
    }

    /**
     * What a registration's lines stand at in all, tax included.
     *
     * @param  Registration  $registration  The registration.
     */
    private function standingOf(Registration $registration): int
    {
        $lines = array_map(static fn (InvoiceLine $line): int => $line->id, $this->app->make(RegistrationReader::class)->linesOf($registration));
        $standing = 0;
        foreach ($this->app->make(LedgerReader::class)->figures($lines) as $figures) {
            $standing += $figures->standing();
        }

        return $standing;
    }

    /**
     * A level's row key, by its public id.
     *
     * @param  string  $id  The public id.
     */
    private function keyOf(string $id): int
    {
        return $this->stored(PricingLevel::class)->where('public_id', $id)->sole()->id;
    }
}
