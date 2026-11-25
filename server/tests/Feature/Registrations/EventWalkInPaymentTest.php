<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\People\Suspensions;
use App\Enums\Catalogue\Permission;
use App\Models\Checkouts\Checkout;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\Payments\Charge;
use App\Models\Registrations\Registration;
use App\Services\Events\EventInstructors;
use App\Services\Registrations\CertificationNotEarnedQueue;
use App\Support\ActedBy;
use App\Support\PublicId;
use App\Support\Purchases\PurchasesSettings;
use App\Support\Registrations\RegistrationSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Agreements\TestAgreements;
use Tests\Support\Purchases\ShownPurchaseTotal;
use Tests\Support\TableText;

/**
 * Paid, or nothing (docs/design.md EVT-40, EVT-3, EVT-4, EVT-9, CERT-5): a seat taken with an event walk-in
 * code is confirmed as any is, at once where it costs nothing and otherwise once paid, and until then is on
 * no roster and is not checked in. A purchase that runs out or a charge that fails leaves nothing owed, no
 * registration, and the code open again for what is left of its time. A payment that arrives after the
 * code's time for a purchase opened within it confirms the seat. Nothing is charged for a purchase that
 * holds a code once its maker no longer teaches the class or is suspended. A person let in past
 * a required certification is no item of the queue of certifications not earned. Who let a person in is
 * read on the roster by who sees every registration, and the code's read tells a signed-in person what it
 * is to them. The secret is in no table, log line, audit entry or hook. A purchase that holds a code is
 * counted in the bound on open purchases of one address, so five walk-ins behind one address pass.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class EventWalkInPaymentTest extends EventWalkInsTestCase
{
    public function test_a_purchase_that_runs_out_leaves_nothing_and_the_code_is_open_again_for_what_is_left(): void
    {
        $this->settings->set(RegistrationSettings::SEAT_HOLD_SECONDS, 120);
        $event = $this->openClass(seats: 1);
        $this->registrations->registered($event, $this->member());
        $code = $this->code($event);
        $opened = $this->buyWith($event, $code);
        $this->answered($opened, 201, 'a visitor with the code');
        $this->assertRefusedCode($this->buyWith($event, $code), 'while the first pays');

        $this->travelTo(CarbonImmutable::now()->addSeconds(121));
        $this->assertSame('open', $this->statusOf($code), 'Open again for the rest of its ten minutes.');
        $this->assertNull($this->purchaseOf($opened)->completed_at);
        $this->assertSame(0, $this->stored(Registration::class)->where('purchase_id', $this->purchaseOf($opened)->id)->count(), 'Nobody was registered.');
        $this->assertNull($this->purchaseOf($opened)->invoice_id, 'Nothing was billed, so nothing is owed.');
        $second = $this->member();
        $this->registerWith($second, $event, $code)->assertStatus(201);
        $this->travelBack();
    }

    /**
     * Several people paying at the door on the building's network call from one address. A purchase that holds
     * a code is counted in the bound on open purchases of one address as any purchase is, and is not lifted
     * from it as the bounds of seats are: five at once pass under the default of ten, and the bound refuses the
     * next past it, which at the default is the eleventh.
     */
    public function test_five_walk_ins_from_one_address_each_open_a_purchase_and_each_is_counted_in_the_bound_of_one_address(): void
    {
        $this->assertSame(PurchasesSettings::DEFAULT_OPEN_PER_ADDRESS, $this->settings->integer(PurchasesSettings::OPEN_PER_ADDRESS));
        $event = $this->openClass(seats: 10);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        // An address of the test's own, so no purchase another test left open counts against it.
        $this->withServerVariables(['REMOTE_ADDR' => sprintf('2001:db8:%x:%x::1', random_int(1, 0xFFFF), random_int(1, 0xFFFF))]);

        // The instructor presses Add a walk-in for each person in turn, and each pays at the door.
        foreach (range(1, 5) as $walkIn) {
            $this->answered($this->buyWith($event, $this->code($event, $teacher)), 201, "walk-in {$walkIn} behind one address");
        }

        $this->settings->set(PurchasesSettings::OPEN_PER_ADDRESS, 5);
        $this->buyWith($event, $this->code($event, $teacher))->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
    }

    public function test_a_charge_that_fails_cancels_the_registration_leaves_nothing_owed_and_the_code_open_again(): void
    {
        $event = $this->openClass(seats: 1);
        $this->registrations->registered($event, $this->member());
        $code = $this->code($event);
        $failing = $this->member('neverWorks');
        $made = $this->registerWith($failing, $event, $code);
        $this->answered($made, 201, 'a member whose card is refused');
        $this->assertSame('paying', $this->statusOf($code));

        $this->work();

        $registration = $this->stored(Registration::class)->where('public_id', (string) $made->json('registrations.0.id'))->sole();
        $this->assertNotNull($registration->canceled_at);
        $this->assertNull($registration->confirmed_at, 'Never confirmed unpaid.');
        $this->assertSame(0, $this->owedBy($failing), 'Nothing is owed for a seat never held.');
        $this->assertSame('open', $this->statusOf($code));
        $this->registerWith($this->member(), $event, $code)->assertStatus(201);
    }

    public function test_a_payment_after_the_codes_ten_minutes_for_a_purchase_opened_within_them_confirms_the_seat(): void
    {
        $event = $this->openClass(seats: 1);
        $this->registrations->registered($event, $this->member());
        $code = $this->code($event);
        $this->travelTo(CarbonImmutable::now()->addSeconds(300));
        $opened = $this->buyWith($event, $code);
        $this->answered($opened, 201, 'a visitor within the code\'s time');
        $this->travelTo(CarbonImmutable::now()->addSeconds(400));
        $this->assertSame('paying', $this->statusOf($code), 'The purchase holds its seat for its own time.');

        $registration = $this->paid($opened);

        $this->assertNotNull($registration->confirmed_at);
        $this->assertSame('used', $this->statusOf($code));
        $this->travelBack();
    }

    public function test_nothing_is_charged_once_the_maker_no_longer_teaches_the_class_or_is_suspended(): void
    {
        $other = $this->openClass(seats: 5);
        $maker = $this->people->withSignIn();
        $this->teach($other, [$maker]);
        $held = $this->buyWith($other, $this->code($other, $maker));
        $this->answered($held, 201, 'a visitor');
        $this->assertTrue($this->app->make(EventInstructors::class)->set($other, [$this->people->withSignIn()]));
        $this->assertRefusedCode($this->beginCheckout($held), 'paying once its maker no longer teaches the class');
        $this->assertSame(0, $this->stored(Checkout::class)->where('purchase_id', $this->purchaseOf($held)->id)->count());

        $third = $this->openClass(seats: 5);
        $suspended = $this->people->withSignIn();
        $this->teach($third, [$suspended]);
        $opened = $this->buyWith($third, $this->code($third, $suspended));
        $this->answered($opened, 201, 'a visitor');
        $this->app->make(Suspensions::class)->suspend($suspended, 'For the test.', ActedBy::person($this->people->withSignIn()));
        $this->assertRefusedCode($this->beginCheckout($opened), 'paying once its maker is suspended');
        $this->assertSame(0, $this->stored(Checkout::class)->where('purchase_id', $this->purchaseOf($opened)->id)->count());
    }

    public function test_a_seat_awaiting_its_payment_is_not_confirmed_and_is_not_checked_in(): void
    {
        $event = $this->openClass(seats: 1);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $this->registrations->registered($event, $this->member());
        $first = $this->stored(EventMeeting::class)->where('event_id', $event->id)->firstOrFail();
        $this->assertInstanceOf(EventMeeting::class, $first);
        $this->travelTo(CarbonImmutable::instance($first->starts_at)->addMinutes(5));
        $made = $this->registerWith($this->member('pending'), $event, $this->code($event, $teacher));
        $this->answered($made, 201, 'a member whose payment is going through');
        $this->work();

        $registration = $this->stored(Registration::class)->where('public_id', (string) $made->json('registrations.0.id'))->sole();
        $this->assertNull($registration->confirmed_at, 'Not confirmed while unpaid.');
        $checkIn = $this->callOperation('POST', '/api/v1/events/'.$event->public_id.'/checkIns', ['eventRegistrationId' => $registration->public_id, 'meetingId' => $first->public_id], $this->signedIn(person: $teacher)[1]);
        $this->assertSame('registrationNotValid', $checkIn->json('error.code'), 'A seat not paid is not checked in.');
        $this->travelBack();
    }

    public function test_a_free_class_confirms_a_seat_taken_with_a_code_at_once(): void
    {
        $event = $this->openClass(seats: 1, nonmember: 0, member: 0);
        $this->registrations->registered($event, $this->member());
        $code = $this->code($event);
        $this->registerWith($this->member(), $event, $code)->assertStatus(201)->assertJsonPath('registrations.0.state', 'confirmed')->assertJsonPath('charge', null);
        $this->assertSame('used', $this->statusOf($code));

        $second = $this->code($event);
        $opened = $this->buyWith($event, $second);
        $this->answered($opened, 201, 'a visitor at a free class');
        $this->callOperationFromRead('POST', '/api/v1/purchases/'.$opened->json('purchase.id').'/complete', ['secret' => (string) $opened->json('secret')], ['Idempotency-Key' => 'complete-'.$this->unknownId()->value])->assertStatus(200);
        $this->assertNotNull($this->stored(Registration::class)->where('purchase_id', $this->purchaseOf($opened)->id)->sole()->confirmed_at);
        $this->assertSame('used', $this->statusOf($second));
    }

    public function test_a_person_let_in_past_a_required_certification_is_no_item_of_the_queue_of_certifications_not_earned(): void
    {
        $event = $this->requiringClass(member: 0);
        $code = $this->code($event);
        $made = $this->registerWith($this->member(), $event, $code);
        $this->answered($made, 201, 'a member who lacks the certification');
        $registration = $this->stored(Registration::class)->where('public_id', (string) $made->json('registrations.0.id'))->sole();
        $this->assertNotNull($registration->confirmed_at);
        $this->assertFalse($registration->certification_on_its_way);

        $bought = $this->paid($this->answered($this->buyWith($event, $this->code($event)), 201, 'a visitor who lacks it'));
        $this->assertFalse($bought->certification_on_its_way);
        $queue = $this->app->make(CertificationNotEarnedQueue::class);
        foreach ([$registration, $bought] as $taken) {
            $id = PublicId::fromText($taken->public_id);
            $this->assertInstanceOf(PublicId::class, $id);
            $this->assertNull($queue->find($id));
        }
    }

    public function test_who_let_a_person_in_is_read_by_who_sees_every_registration_and_not_by_the_instructor(): void
    {
        $event = $this->openClass(seats: 1, nonmember: 0, member: 0);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $before = $this->registrations->registered($event, $this->member())->registrations[0];
        $walkIn = $this->registerWith($this->member(), $event, $this->code($event, $teacher))->assertStatus(201);
        $walkInId = (string) $walkIn->json('registrations.0.id');
        [, $admin] = $this->signedIn([Permission::EventsEventRosterView, Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView], person: $this->member(null));

        $rows = [];
        foreach ((array) $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/registrations', headers: $admin)->assertStatus(200)->json('items') as $row) {
            $rows[$row['id']] = $row;
        }
        $this->assertSame($teacher->public_id, $rows[$walkInId]['walkInBy']['id'] ?? null);
        $this->assertArrayHasKey('walkInBy', $rows[$before->public_id]);
        $this->assertNull($rows[$before->public_id]['walkInBy'], 'Null for a registration made without a code.');

        foreach ((array) $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/registrations', headers: $this->signedIn(person: $teacher)[1])->assertStatus(200)->json('items') as $row) {
            $this->assertArrayNotHasKey('walkInBy', $row, 'An instructor is not given it.');
        }
    }

    public function test_the_codes_read_tells_a_signed_in_person_what_it_is_to_them(): void
    {
        $event = $this->openClass(seats: 1, agreementsAsked: true);
        $this->registrations->registered($event, $this->member());
        $code = $this->code($event);
        $path = '/api/v1/eventWalkInCodes/'.$code['id'].'?secret='.urlencode($code['secret']);
        $this->assertArrayNotHasKey('yours', (array) $this->callOperation('GET', $path)->assertStatus(200)->json(), 'Nobody signed in is told nothing of theirs.');

        $person = $this->people->withSignIn();
        $read = $this->callOperation('GET', $path, headers: $this->signedIn(person: $person)[1])->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
        $this->assertSame(['mayRegister' => true, 'missing' => null, 'toSign' => [['documentId' => $this->placeAgreement->public_id, 'versionNumber' => 1, 'title' => $this->app->make(TestAgreements::class)->currentVersions([$this->placeAgreement])[$this->placeAgreement->id]->title]], 'others' => []], ApiTestCase::withoutTags($read->json('yours')), 'A full class is lifted, and the agreement is still to sign.');

        $member = $this->member();
        $this->registerWith($member, $event, $code)->assertStatus(201);
        $this->work();
        $after = $this->callOperation('GET', $path, headers: $this->signedIn(person: $member)[1])->assertStatus(200);
        $this->assertSame(['mayRegister' => false, 'missing' => ['code' => 'walkInCodeRefused', 'words' => self::REFUSED], 'toSign' => [], 'others' => []], ApiTestCase::withoutTags($after->json('yours')));
    }

    public function test_the_secret_is_in_no_table_log_line_audit_entry_or_hook_after_registering_with_it(): void
    {
        $event = $this->openClass(seats: 1);
        $this->registrations->registered($event, $this->member());
        $saved = $this->code($event);
        $this->registerWith($this->member(), $event, $saved)->assertStatus(201)->assertHeader('Cache-Control', 'no-store');
        $this->work();
        $bought = $this->code($event);
        $this->paid($this->answered($this->buyWith($event, $bought), 201, 'a visitor'));
        $wrong = $this->code($event);
        $this->assertRefusedCode($this->buyWith($event, ['id' => $wrong['id'], 'secret' => $wrong['secret'].'x']), 'a wrong secret');
        $tables = array_values(array_map(strval(...), DB::table('pg_tables')->where('schemaname', 'public')->orderBy('tablename')->pluck('tablename')->all()));

        foreach ([$saved['secret'], $bought['secret'], $wrong['secret']] as $secret) {
            $this->assertFalse(TableText::anyHolds($tables, $secret), 'No table holds the secret.');
            $this->assertStringNotContainsString($secret, json_encode($this->recordedLog()->entries(), JSON_THROW_ON_ERROR), 'No log line holds it.');
        }
        $this->assertGreaterThan(0, $this->stored(Charge::class)->count());
    }

    /**
     * Begin the checkout of a purchase a call opened, as a payer's browser does.
     *
     * @param  TestResponse<Response>  $opened  The answer that opened it.
     * @return TestResponse<Response>
     */
    private function beginCheckout(TestResponse $opened): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/purchases/'.$opened->json('purchase.id').'/checkouts', ['secret' => (string) $opened->json('secret'), 'pluginId' => $this->plugin->id->value, 'expectedTotal' => ShownPurchaseTotal::of($this->app, $opened->json('purchase.id'))], ['Idempotency-Key' => 'pay-'.$this->unknownId()->value]);
    }
}
