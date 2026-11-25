<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Models\Events\Event;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Registrations\Registration;
use App\Support\EventGround\EventTermsSettings;
use App\Support\Events\SeatsTaken;
use Carbon\CarbonImmutable;

/**
 * Canceling a registration (docs/design.md EVT-7, PAY-10, PAY-16; proposal N7 of the plan): a cancel
 * before the deadline orders a full refund once, and a second call orders none and answers the same; a
 * cancel after it gives back the share the terms give; the seat is let go at once; a person cancels their
 * own until the event starts and an admin at any time; a registration whose payment is still going
 * through is not canceled yet; and another person's is refused as an id of nobody is.
 */
final class CancelEventRegistrationTest extends RegistrationsTestCase
{
    public function test_a_cancel_before_the_deadline_orders_a_full_refund_once_and_a_second_call_orders_none(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $event = $this->membersClass(seats: 2, price: 2500);
        $registration = $this->registrations->registered($event, $member)->registrations[0];
        $this->work();
        $path = '/api/v1/eventRegistrations/'.$registration->public_id.'/cancel';

        $first = $this->callOperationFromRead('POST', $path, ['reason' => 'I cannot come after all.'], $as)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');

        $first->assertJsonPath('registration.state', 'canceled')->assertJsonPath('givenBack.amount', 2500)->assertJsonPath('registration.cancelReason', 'I cannot come after all.');
        $this->assertSame([$event->id => 0], $this->app->make(SeatsTaken::class)->of([$event->id]), 'A cancel lets the seat go at once.');
        $second = $this->callOperationFromRead('POST', $path, [], $as)->assertStatus(200);
        $this->assertSame($first->json('refundOrderId'), $second->json('refundOrderId'));
        $this->assertSame(1, $this->stored(RefundOrder::class)->where('person_id', $member->id)->count());
        $this->assertSame('ordered', $this->stored(RefundOrder::class)->where('public_id', $first->json('refundOrderId'))->sole()->state->value, 'It is confirmed by the cancel, with no admin.');
        $this->assertSame(1, $this->hooksOf('registration.canceled', $registration->public_id));
    }

    public function test_a_cancel_after_the_deadline_gives_back_the_share_the_terms_give(): void
    {
        $this->settings->set(EventTermsSettings::REFUND_AFTER_DEADLINE, 40);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $event = $this->soon(2500, 10);
        $registration = $this->registrations->registered($event, $member)->registrations[0];
        $this->work();

        $this->callOperationFromRead('POST', '/api/v1/eventRegistrations/'.$registration->public_id.'/cancel', [], $as)->assertStatus(200)
            ->assertJsonPath('givenBack.amount', 1000);
    }

    public function test_a_cancel_after_the_deadline_gives_nothing_back_where_the_share_is_none(): void
    {
        $member = $this->member();
        $event = $this->soon(2500, 10);
        $registration = $this->registrations->registered($event, $member)->registrations[0];
        $this->work();

        $canceled = $this->registrations->canceled($registration, $member);

        $this->assertNull($canceled->refund);
        $this->assertSame(0, $this->stored(RefundOrder::class)->where('person_id', $member->id)->count());
    }

    public function test_a_person_cancels_until_the_event_starts_and_an_admin_after(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $event = $this->soon(0, 2);
        $registration = $this->registrations->registered($event, $member)->registrations[0];
        $path = '/api/v1/eventRegistrations/'.$registration->public_id.'/cancel';
        $this->travelTo(CarbonImmutable::now()->addHours(3));
        [, $asAdmin] = $this->signedIn([Permission::EventsEventPurchaseDelete, Permission::EventsEventRegistrationCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventRegistrationCancel]);

        $this->callOperationFromRead('POST', $path, [], $as)->assertStatus(409)->assertJsonPath('error.code', 'registrationClosed');
        $this->assertNull($this->stored(Registration::class)->whereKey($registration->id)->value('canceled_at'));
        $this->callOperationFromRead('POST', $path, ['reason' => 'Moved to another night.'], $asAdmin)->assertStatus(200)->assertJsonPath('registration.state', 'canceled');
    }

    public function test_a_registration_whose_payment_is_going_through_is_not_canceled_yet(): void
    {
        $member = $this->member('pending');
        [, $as] = $this->signedIn(person: $member);
        $registration = $this->registrations->registered($this->membersClass(), $member)->registrations[0];

        $this->callOperationFromRead('POST', '/api/v1/eventRegistrations/'.$registration->public_id.'/cancel', [], $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'paymentUnderWay');

        $this->assertNull($this->stored(Registration::class)->whereKey($registration->id)->value('canceled_at'));
    }

    public function test_another_persons_registration_is_refused_as_an_id_of_nobody_and_an_undeclared_field_is_refused(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $theirs = $this->registrations->registered($this->membersClass(price: 0), $this->member())->registrations[0];
        $mine = $this->registrations->registered($this->membersClass(price: 0), $member)->registrations[0];

        $unknown = $this->callOperationFromRead('POST', '/api/v1/eventRegistrations/'.$this->unknownId()->value.'/cancel', [], $as)->assertStatus(403);
        $this->callOperationFromRead('POST', '/api/v1/eventRegistrations/'.$theirs->public_id.'/cancel', [], $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error', $unknown->json('error'));
        $this->callOperationFromRead('POST', '/api/v1/eventRegistrations/'.$mine->public_id.'/cancel', ['refund' => 100], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->assertNull($this->stored(Registration::class)->whereKey($theirs->id)->value('canceled_at'));
        $this->assertNull($this->stored(Registration::class)->whereKey($mine->id)->value('canceled_at'));
    }

    /**
     * A class for members that starts in some hours, inside the cancel deadline.
     *
     * @param  int  $price  The member's price.
     * @param  int  $hours  How many hours from now it starts.
     */
    private function soon(int $price, int $hours): Event
    {
        $course = $this->ground->membersCourse($this->money($price), 4);

        return $this->events->membersClass($this->ground->area(), $this->category, $course, CarbonImmutable::now()->addHours($hours)->startOfHour()->toDateTimeImmutable());
    }
}
