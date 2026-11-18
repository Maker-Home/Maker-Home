<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Support\Registrations\RegistrationSettings;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Attendance is not submitted while a person is paying for a seat with an event walk-in code (docs/design.md
 * EVT-40, EVT-10): refused while a purchase opened with a code is open, and while a registration made with
 * a code by saved method awaits its payment, with nothing submitted; accepted once that payment is
 * confirmed, the registration canceled, or the purchase run out. So a charge ordered before the submission
 * settles into a seat the instructor can still check in.
 */
final class EventWalkInSubmissionTest extends EventWalkInsTestCase
{
    /** The words of the refusal. */
    private const string PAYING = 'You can\'t submit attendance while a person is paying for a walk-in. Try again in a few minutes.';

    public function test_refused_while_a_purchase_with_a_code_is_open_and_accepted_once_it_runs_out(): void
    {
        $this->settings->set(RegistrationSettings::SEAT_HOLD_SECONDS, 120);
        [$event, $teacher] = $this->startedClass();
        $this->answered($this->buyWith($event, $this->code($event, $teacher)), 201, 'a visitor with the code');

        $this->assertPaying($this->submit($event, $teacher), $event);

        $this->travelTo(CarbonImmutable::now()->addSeconds(121));
        $this->answered($this->submit($event, $teacher), 200, 'the purchase ran out');
        $this->travelBack();
    }

    public function test_refused_while_a_registration_with_a_code_awaits_its_payment_and_accepted_once_confirmed(): void
    {
        [$event, $teacher] = $this->startedClass();
        $made = $this->answered($this->registerWith($this->member(), $event, $this->code($event, $teacher)), 201, 'a member by saved method');

        $this->assertPaying($this->submit($event, $teacher), $event);

        $this->work();
        $this->assertNotNull($this->stored(Registration::class)->where('public_id', (string) $made->json('registrations.0.id'))->sole()->confirmed_at);
        $this->answered($this->submit($event, $teacher), 200, 'the payment is confirmed');
        $this->travelBack();
    }

    public function test_accepted_once_a_registration_with_a_code_is_canceled_for_its_failed_charge(): void
    {
        [$event, $teacher] = $this->startedClass();
        $made = $this->answered($this->registerWith($this->member('neverWorks'), $event, $this->code($event, $teacher)), 201, 'a member whose card is refused');
        $this->assertPaying($this->submit($event, $teacher), $event);

        $this->work();
        $this->assertNotNull($this->stored(Registration::class)->where('public_id', (string) $made->json('registrations.0.id'))->sole()->canceled_at);
        $this->answered($this->submit($event, $teacher), 200, 'the registration is canceled');
        $this->travelBack();
    }

    /**
     * A class for everyone with a price, its instructor, and the clock moved to five minutes after its
     * meeting started.
     *
     * @return array{0: Event, 1: Person}
     */
    private function startedClass(): array
    {
        $event = $this->openClass(seats: 5);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $meeting = $this->stored(EventMeeting::class)->where('event_id', $event->id)->firstOrFail();
        $this->assertInstanceOf(EventMeeting::class, $meeting);
        $this->travelTo(CarbonImmutable::instance($meeting->starts_at)->addMinutes(5));

        return [$event, $teacher];
    }

    /**
     * Submit a class's attendance, under a key of its own.
     *
     * @param  Event  $event  The class.
     * @param  Person  $teacher  Its instructor.
     * @return TestResponse<Response>
     */
    private function submit(Event $event, Person $teacher): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/events/'.$event->public_id.'/attendanceSubmission', headers: [...$this->signedIn(person: $teacher)[1], 'Idempotency-Key' => 'submit-'.$this->unknownId()->value]);
    }

    /**
     * Hold an answer to the refusal of a submission while a person pays with a code, with nothing submitted.
     *
     * @param  TestResponse<Response>  $response  The answer.
     * @param  Event  $event  The class.
     */
    private function assertPaying(TestResponse $response, Event $event): void
    {
        $this->answered($response, 409, 'while a person pays with a code');
        $this->assertSame('paymentUnderWay', $response->json('error.code'));
        $this->assertSame(self::PAYING, $response->json('error.message'));
        $this->assertNull($this->stored(Event::class)->whereKey($event->id)->sole()->attendance_submitted_at, 'Nothing is submitted.');
    }
}
