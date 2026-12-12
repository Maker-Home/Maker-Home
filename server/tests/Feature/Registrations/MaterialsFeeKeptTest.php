<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Pricing\PriceQuotes;
use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Models\Events\Event;
use App\Models\Events\PricingLevel;
use App\Models\Ledger\Payment;
use App\Models\PaymentReports\RefundOrder;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Ledger\Ledger;
use App\Services\Pricing\PricingQuotes;
use App\Services\Registrations\RegistrationReader;
use App\Support\Ledger\NewPayment;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Database\Fixtures\PricingFixture;
use Illuminate\Support\Facades\DB;

/**
 * The materials fee kept at a cancel (docs/design.md EVT-7), a payments path tested whole: where a course
 * or a general event keeps it, a cancel after the time for changing the pricing level gives back the seat by
 * the event's terms and nothing of the materials fee, to the card or as credit, whoever cancels; before that
 * time, and where the organization moved the event after the seat was taken, everything is given back. The
 * registration says from when the fee is kept, before the press and in the cancel's answer. The setting is
 * taken only where a time for changing is set.
 */
final class MaterialsFeeKeptTest extends EventWalkInsTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->swap(PriceQuotes::class, $this->app->make(PricingQuotes::class));
    }

    public function test_a_course_keeps_the_fee_only_where_a_time_for_changing_is_set(): void
    {
        [, $manager] = $this->signedIn([Permission::EventsCourseCreate, Permission::EventsCourseEdit, Permission::EventsCourseView]);
        $level = ['name' => 'Regular', 'memberPrice' => ['amount' => 2000, 'currency' => self::CURRENCY], 'nonmemberPrice' => ['amount' => 3000, 'currency' => self::CURRENCY], 'materialsFee' => ['amount' => 500, 'currency' => self::CURRENCY]];
        $refused = $this->callOperation('POST', '/api/v1/courses', ['name' => 'Sample fee course '.bin2hex(random_bytes(3)), 'pricingLevels' => [$level], 'keepsMaterialsFee' => true], [...$manager, 'Idempotency-Key' => 'course-'.$this->unknownId()->value])
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertSame('Set until when people may change their option first.', $refused->json('error.fields.keepsMaterialsFee'));

        $made = $this->callOperation('POST', '/api/v1/courses', ['name' => 'Sample fee course '.bin2hex(random_bytes(3)), 'pricingLevels' => [$level], 'pricingLevelChangeHoursBefore' => 48, 'keepsMaterialsFee' => true], [...$manager, 'Idempotency-Key' => 'course-'.$this->unknownId()->value])
            ->assertStatus(201)->assertJsonPath('keepsMaterialsFee', true);
        $path = '/api/v1/courses/'.$made->json('id');
        $this->callOperationFromRead('PATCH', $path, ['pricingLevelChangeHoursBefore' => null], $manager)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->callOperationFromRead('PATCH', $path, ['pricingLevelChangeHoursBefore' => null, 'keepsMaterialsFee' => false], $manager)->assertStatus(200)->assertJsonPath('keepsMaterialsFee', false);
    }

    public function test_a_general_event_keeps_the_fee_only_where_a_time_for_changing_is_set(): void
    {
        [, $as] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $event = $this->leveledEvent([['Regular', 2000, 3000, 500], ['Twin', 2000, 3000, 500]]);
        $path = '/api/v1/events/'.$event->public_id;

        $this->callOperationFromRead('PATCH', $path, ['keepsMaterialsFee' => true], $as)->assertStatus(400)->assertJsonPath('error.fields.keepsMaterialsFee', 'Set until when people may change their option first.');
        $this->callOperationFromRead('PATCH', $path, ['keepsMaterialsFee' => true, 'pricingLevelChangeHoursBefore' => 72], $as)->assertStatus(200);
        $this->callOperation('GET', $path, headers: $as)->assertStatus(200)->assertJsonPath('keepsMaterialsFee', true);
    }

    public function test_a_cancel_after_the_time_for_changing_gives_back_the_seat_alone_and_says_so_before_and_after(): void
    {
        [$registration, $as] = $this->paidByCard(20 * 24);
        $read = $this->callOperation('GET', '/api/v1/eventRegistrations/'.$registration->public_id, headers: $as)->assertStatus(200);
        $this->assertNotNull($read->json('materialsFeeKeptFrom'), 'The page says before the press that the fee is kept.');

        $canceled = $this->callOperationFromRead('POST', '/api/v1/eventRegistrations/'.$registration->public_id.'/cancel', [], $as)->assertStatus(200)
            ->assertJsonPath('givenBack.amount', 2000)->assertJsonPath('heldAsCredit', null);

        $this->assertSame($read->json('materialsFeeKeptFrom'), $canceled->json('registration.materialsFeeKeptFrom'));
        $this->assertLessThan(strtotime((string) $canceled->json('registration.canceledAt')), strtotime((string) $canceled->json('registration.materialsFeeKeptFrom')), 'Canceled after the fee was kept.');
    }

    public function test_a_cancel_before_the_time_for_changing_gives_back_everything(): void
    {
        [$registration, $as] = $this->paidByCard(24);

        $this->callOperationFromRead('POST', '/api/v1/eventRegistrations/'.$registration->public_id.'/cancel', [], $as)->assertStatus(200)
            ->assertJsonPath('givenBack.amount', 2500);
    }

    public function test_an_admins_cancel_after_the_time_keeps_the_fee_too(): void
    {
        [$registration, , , $member] = $this->paidByCard(20 * 24);
        [, $admin] = $this->signedIn([Permission::EventsEventRegistrationCancel, Permission::EventsEventRegistrationView, Permission::MembersPersonView]);

        $this->callOperationFromRead('POST', '/api/v1/eventRegistrations/'.$registration->public_id.'/cancel', ['reason' => 'Asked at the desk.'], $admin)->assertStatus(200);

        $this->assertSame(2000, $this->stored(RefundOrder::class)->where('person_id', $member->id)->sole()->amount);
    }

    public function test_a_seat_paid_in_cash_gives_back_the_seat_as_credit_and_keeps_the_fee(): void
    {
        $event = $this->keeping(20 * 24);
        $ids = $this->levelIds($event);
        $member = $this->member();
        [, $admin] = $this->signedIn([Permission::EventsEventRegistrationCreate, Permission::MembersPersonView]);
        $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/registrations', ['personId' => $member->public_id, 'reason' => 'At the desk.', 'withoutCharge' => false, 'pricingLevelId' => $ids['Regular']], [...$admin, 'Idempotency-Key' => 'admin-'.$this->unknownId()->value])->assertStatus(201);
        $registration = $this->stored(Registration::class)->where('event_id', $event->id)->where('person_id', $member->id)->sole();
        $cash = DB::transaction(fn (): Payment|Refusal => $this->app->make(Ledger::class)->recordPayment(new NewPayment($member, new Money(2500, self::CURRENCY), LedgerPaymentMethod::Cash, 'cash.'.$this->unknownId()->value, $this->ledgerRows->day(0), $this->app->make(RegistrationReader::class)->linesOf($registration), recordedBy: $this->people->person())));
        $this->assertInstanceOf(Payment::class, $cash);

        $this->callOperationFromRead('POST', '/api/v1/eventRegistrations/'.$registration->public_id.'/cancel', [], $this->signedIn(person: $member)[1])->assertStatus(200)
            ->assertJsonPath('heldAsCredit.amount', 2000)->assertJsonPath('givenBack', null);
    }

    public function test_an_event_the_organization_moved_after_the_seat_was_taken_gives_everything_back(): void
    {
        [$registration, $as, $event] = $this->paidByCard(20 * 24);
        $this->byHand($event, ['moved_at' => now()->addMinute(), 'move_reason' => 'The room changed.']);
        $this->travel(2)->minutes();
        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$registration->public_id, headers: $as)->assertJsonPath('materialsFeeKeptFrom', null);

        $this->callOperationFromRead('POST', '/api/v1/eventRegistrations/'.$registration->public_id.'/cancel', [], $as)->assertStatus(200)
            ->assertJsonPath('givenBack.amount', 2500);
    }

    /**
     * A general event of two levels that keeps the materials fee: Regular, a member's 20.00 with a fee of
     * 5.00, and Twin, the same, every line untaxed, starting in ten days.
     *
     * @param  int  $hours  Until how many hours before the start a person changes the level.
     */
    private function keeping(int $hours): Event
    {
        $event = $this->leveledEvent([['Regular', 2000, 3000, 500], ['Twin', 2000, 3000, 500]]);
        $this->byHand($event, ['pricing_level_change_hours_before' => $hours, 'keeps_materials_fee' => true]);
        $untaxed = $this->app->make(PricingFixture::class)->taxClass(taxed: false);
        foreach ($this->stored(PricingLevel::class)->where('event_id', $event->id)->get() as $level) {
            $this->byHand($level, ['seat_tax_class_key' => $untaxed->key, 'materials_fee_tax_class_key' => $untaxed->key]);
        }

        return $event;
    }

    /**
     * A member registered at the Regular level of such an event with their saved method, the charge settled.
     *
     * @param  int  $hours  Until how many hours before the start a person changes the level.
     * @return array{0: Registration, 1: array<string, string>, 2: Event, 3: Person} The registration, the member's headers, the event and the member.
     */
    private function paidByCard(int $hours): array
    {
        $event = $this->keeping($hours);
        $member = $this->member();
        $this->registerWith($member, $event, null, ['pricingLevelIds' => [$this->levelIds($event)['Regular']]])->assertStatus(201);
        $this->work();
        $registration = $this->stored(Registration::class)->where('event_id', $event->id)->where('person_id', $member->id)->sole();

        return [$registration, $this->signedIn(person: $member)[1], $event, $member];
    }
}
