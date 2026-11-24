<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\InstructorPay\CorrectInstructorEarningRequest;
use App\Http\Requests\InstructorPay\ListInstructorEarningsRequest;
use App\Jobs\InstructorPay\WorkOutInstructorEarnings;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\Ledger\Payment;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Ledger\Ledger;
use App\Support\ActedBy;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeActorContext;

/**
 * The base of the tests of what instructors earned (docs/design.md INS-4, INS-5): a treasurer, setting a
 * class's arrangement, checking people in as an admin who runs events, submitting attendance once the last
 * meeting has started, paying and refunding a seat, working the queued jobs of the part, and reading,
 * approving and correcting lines through the API.
 */
abstract class EarningsTestCase extends InstructorPayTestCase
{
    /** The form requests the operations bind, forgotten after each call. */
    private const array FORM_REQUESTS = [ListInstructorEarningsRequest::class, CorrectInstructorEarningRequest::class];

    /**
     * Call an operation, as the base class does, forgetting the form requests the call bound.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        foreach (self::FORM_REQUESTS as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * A treasurer: who reads, approves and corrects every line, sets arrangements and sees people.
     *
     * @param  ?Person  $person  Who; a new person when null.
     * @return array{0: Person, 1: array<string, string>}
     */
    protected function treasurer(?Person $person = null): array
    {
        return $this->signedIn([Permission::MoneyInstructorEarningView, Permission::MoneyInstructorPaymentView, Permission::MoneyInstructorEarningApprove, Permission::MoneyInstructorEarningCorrect, Permission::MoneyInstructorPaymentCreate, Permission::MoneyInstructorPaymentVoid, Permission::MoneyPayArrangementDelete, Permission::MoneyPayArrangementEdit, Permission::EventsCourseView, Permission::EventsEventView, Permission::EventsEventPublisherView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView], person: $person);
    }

    /**
     * Set a class's own arrangement as the treasurer does.
     *
     * @param  Event  $event  The class.
     * @param  array<string, mixed>  $body  The arrangement and the shares.
     */
    protected function arrange(Event $event, array $body): void
    {
        [, $as] = $this->treasurer();
        $this->setEvent($event, $body, $as)->assertStatus(200);
    }

    /**
     * Check a registration in at a meeting as an admin who runs events, at the meeting's start; the clock is put back.
     *
     * @param  Event  $event  The class.
     * @param  Registration  $registration  The registration.
     * @param  EventMeeting  $meeting  The meeting.
     * @return string The check-in's id.
     */
    protected function checkedIn(Event $event, Registration $registration, EventMeeting $meeting): string
    {
        $this->travelTo($meeting->starts_at->addMinutes(5));
        $made = $this->checkIn($event, $registration, $meeting, $this->eventsAdmin())->assertStatus(201);
        $this->travelBack();

        return (string) $made->json('id');
    }

    /**
     * An admin who runs events and takes attendance at any time, check-ins among it, the header that names them.
     *
     * @return array<string, string>
     */
    protected function eventsAdmin(): array
    {
        return $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView, Permission::EventsEventRosterView, Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate], person: $this->member(null))[1];
    }

    /**
     * Submit a class's attendance as its instructor does, half an hour into its last meeting; the clock is put back.
     *
     * @param  Event  $event  The class.
     * @param  Person  $teacher  Its instructor.
     */
    protected function submitLast(Event $event, Person $teacher): void
    {
        $meetings = $this->meetings($event);
        $this->travelTo($meetings[count($meetings) - 1]->starts_at->addMinutes(30));
        [, $as] = $this->signedIn(person: $teacher);
        $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/submitAttendance', headers: $as)->assertStatus(200);
        $this->travelBack();
    }

    /**
     * Each instructor's lines of a class, by the instructor's row key, the oldest first.
     *
     * @param  Event  $event  The class.
     * @return array<int, list<InstructorEarning>>
     */
    protected function earningsOf(Event $event): array
    {
        $lines = [];
        foreach ($this->stored(InstructorEarning::class)->where('event_id', $event->id)->orderBy('id')->get()->all() as $line) {
            $lines[$line->person_id][] = $line;
        }

        return $lines;
    }

    /**
     * What each instructor's lines of a class total, by the instructor's row key.
     *
     * @param  Event  $event  The class.
     * @return array<int, int>
     */
    protected function totalsOf(Event $event): array
    {
        return array_map(static fn (array $lines): int => array_sum(array_map(static fn (InstructorEarning $line): int => $line->amount, $lines)), $this->earningsOf($event));
    }

    /**
     * Work the part's queued jobs, as a worker does, each once.
     *
     * @return int How many were worked.
     */
    protected function workEarnings(): int
    {
        $worked = 0;
        foreach (DB::table('jobs')->orderBy('id')->get(['id', 'payload']) as $row) {
            $command = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $job = is_string($command) ? unserialize($command, ['allowed_classes' => [WorkOutInstructorEarnings::class]]) : null;
            if (! $job instanceof WorkOutInstructorEarnings) {
                continue;
            }
            DB::table('jobs')->where('id', $row->id)->delete();
            $this->actors->actingAs(FakeActorContext::job('queuedJob:instructorPay'), fn (): mixed => $this->app->call($job->handle(...)));
            $worked++;
        }

        return $worked;
    }

    /**
     * How many of the part's jobs wait on the queue.
     */
    protected function earningJobs(): int
    {
        return DB::table('jobs')->where('payload', 'like', '%WorkOutInstructorEarnings%')->count();
    }

    /**
     * A member registered for a class with a price, their seat paid with their saved method.
     *
     * @param  Event  $event  The class.
     */
    protected function paidSeat(Event $event): Registration
    {
        $registration = $this->registrations->registered($event, $this->member())->registrations[0];
        $this->work();
        $paid = $this->stored(Registration::class)->whereKey($registration->id)->sole();
        $this->assertNotNull($paid->confirmed_at, 'The seat is paid.');

        return $paid;
    }

    /**
     * A class as it is stored now.
     *
     * @param  Event  $event  The class.
     */
    protected function fresh(Event $event): Event
    {
        return $this->stored(Event::class)->whereKey($event->id)->sole();
    }

    /**
     * The payment a member made for their seat.
     *
     * @param  Registration  $registration  The registration.
     */
    protected function paymentOf(Registration $registration): Payment
    {
        return $this->stored(Payment::class)->where('payer_person_id', $registration->person_id)->orderByDesc('id')->firstOrFail();
    }

    /**
     * Give back part of a payment, recorded as made outside.
     *
     * @param  Payment  $payment  The payment.
     * @param  int  $amount  How much, in minor units.
     */
    protected function refund(Payment $payment, int $amount): void
    {
        $refund = DB::transaction(fn (): object => $this->app->make(Ledger::class)->recordOutsideRefund($payment, new Money($amount, $payment->currency), now()->format('Y-m-d'), 'Left early.', null, ActedBy::system()));
        $this->assertNotInstanceOf(Refusal::class, $refund);
    }

    /**
     * Set the figure an instructor is to have for a class, through the operation, with a reason.
     *
     * @param  InstructorEarning  $line  A line of the instructor and the class.
     * @param  int  $figure  The figure, in minor units.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  ?string  $key  The idempotency key; a new one when null.
     * @return TestResponse<Response>
     */
    protected function setTo(InstructorEarning $line, int $figure, array $as, ?string $key = null): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/instructorEarnings/'.$line->public_id.'/correct', ['amount' => $this->amount($figure), 'reason' => 'The second hour was cut short.'], [...$as, 'Idempotency-Key' => $key ?? 'change-'.$this->unknownId()->value]);
    }

    /**
     * A class paid all of its fees, its one seat of 2500 paid, its attendance submitted.
     *
     * @return array{0: Event, 1: Person, 2: Registration} The class, its instructor and the seat.
     */
    protected function feeClass(): array
    {
        $event = $this->membersClass(price: 2500, days: 3);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $this->arrange($event, ['type' => 'feePercent', 'percent' => 100, 'materialsFeeCounts' => false]);
        $seat = $this->paidSeat($event);
        $this->submitLast($event, $teacher);

        return [$event, $teacher, $seat];
    }

    /**
     * A line of a class as the treasurer lists it.
     *
     * @param  Event  $event  The class.
     * @param  InstructorEarning  $line  The line.
     * @return array<string, mixed>
     */
    protected function listedLine(Event $event, InstructorEarning $line): array
    {
        $found = array_values(array_filter($this->listed($event), static fn (array $item): bool => $item['id'] === $line->public_id));
        $this->assertCount(1, $found);

        return $found[0];
    }

    /**
     * List every line of a class as the treasurer.
     *
     * @param  Event  $event  The class.
     * @return list<array<string, mixed>>
     */
    protected function listed(Event $event): array
    {
        [, $as] = $this->treasurer();

        /** @var list<array<string, mixed>> */
        return (array) $this->callOperation('GET', '/api/v1/instructorEarnings?eventId='.$event->public_id, headers: $as)->assertStatus(200)->json('items');
    }
}
