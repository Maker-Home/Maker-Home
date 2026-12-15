<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\InstructorPay\CorrectPersonEarningRequest;
use App\Http\Requests\InstructorPay\ListAllPersonEarningsRequest;
use App\Jobs\InstructorPay\WorkOutPersonEarnings;
use App\Models\InstructorPay\PersonEarning;
use App\Models\Ledger\Payment;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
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
 * class's arrangement, checking people in as an admin who runs events, submitting attendance once the class
 * has started, paying and refunding a seat, working the queued jobs of the part, and reading,
 * approving and correcting lines through the API.
 */
abstract class EarningsTestCase extends InstructorPayTestCase
{
    /** The form requests the operations bind, forgotten after each call. */
    private const array FORM_REQUESTS = [ListAllPersonEarningsRequest::class, CorrectPersonEarningRequest::class];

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
        return $this->signedIn([Permission::MoneyPersonEarningView, Permission::MoneyPersonPaymentView, Permission::MoneyPersonEarningApprove, Permission::MoneyPersonEarningCorrect, Permission::MoneyPersonPaymentCreate, Permission::MoneyPersonPaymentVoid, Permission::MoneyPayArrangementDelete, Permission::MoneyPayArrangementEdit, Permission::EventsProgramView, Permission::EventsSessionView, Permission::EventsSessionPublisherView, Permission::MembersPersonView, Permission::MembersPersonPhotoView], person: $person);
    }

    /**
     * Set a class's own arrangement as the treasurer does.
     *
     * @param  Session  $session  The class.
     * @param  array<string, mixed>  $body  The arrangement and the shares.
     */
    protected function arrange(Session $session, array $body): void
    {
        [, $as] = $this->treasurer();
        $this->setSession($session, $body, $as)->assertStatus(200);
    }

    /**
     * Check a registration in at a class as an admin who runs events, at the session's start; the clock is put back.
     *
     * @param  Session  $session  The class.
     * @param  Registration  $registration  The registration.
     * @return string The check-in's id.
     */
    protected function checkedIn(Session $session, Registration $registration): string
    {
        $this->travelTo($session->starts_at->addMinutes(5));
        $made = $this->checkIn($session, $registration, $this->sessionsAdmin())->assertStatus(201);
        $this->travelBack();

        return (string) $made->json('id');
    }

    /**
     * An admin who runs sessions and takes attendance at any time, check-ins among it, the header that names them.
     *
     * @return array<string, string>
     */
    protected function sessionsAdmin(): array
    {
        return $this->signedIn([Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit, Permission::EventsSessionView, Permission::EventsSessionPublisherView, Permission::EventsRosterView, Permission::EventsSessionPurchaseView, Permission::EventsRegistrationView, Permission::EventsSessionWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsCheckInCreate], person: $this->member(null))[1];
    }

    /**
     * Submit a session's attendance as its instructor does, half an hour into it; the clock is put back.
     *
     * @param  Session  $session  The class.
     * @param  Person  $teacher  Its instructor.
     */
    protected function submitLast(Session $session, Person $teacher): void
    {
        $this->travelTo($session->starts_at->addMinutes(30));
        [, $as] = $this->signedIn(person: $teacher);
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/submitAttendance', headers: $as)->assertStatus(200);
        $this->travelBack();
    }

    /**
     * Each instructor's lines of a class, by the instructor's row key, the oldest first.
     *
     * @param  Session  $session  The class.
     * @return array<int, list<PersonEarning>>
     */
    protected function earningsOf(Session $session): array
    {
        $lines = [];
        foreach ($this->stored(PersonEarning::class)->where('session_id', $session->id)->orderBy('id')->get()->all() as $line) {
            $lines[$line->person_id][] = $line;
        }

        return $lines;
    }

    /**
     * What each instructor's lines of a class total, by the instructor's row key.
     *
     * @param  Session  $session  The class.
     * @return array<int, int>
     */
    protected function totalsOf(Session $session): array
    {
        return array_map(static fn (array $lines): int => array_sum(array_map(static fn (PersonEarning $line): int => $line->amount, $lines)), $this->earningsOf($session));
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
            $job = is_string($command) ? unserialize($command, ['allowed_classes' => [WorkOutPersonEarnings::class]]) : null;
            if (! $job instanceof WorkOutPersonEarnings) {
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
        return DB::table('jobs')->where('payload', 'like', '%WorkOutPersonEarnings%')->count();
    }

    /**
     * A member registered for a class with a price, their seat paid with their saved method.
     *
     * @param  Session  $session  The class.
     */
    protected function paidSeat(Session $session): Registration
    {
        $registration = $this->registrations->registered($session, $this->member())->registrations[0];
        $this->work();
        $paid = $this->stored(Registration::class)->whereKey($registration->id)->sole();
        $this->assertNotNull($paid->confirmed_at, 'The seat is paid.');

        return $paid;
    }

    /**
     * A class as it is stored now.
     *
     * @param  Session  $session  The class.
     */
    protected function fresh(Session $session): Session
    {
        return $this->stored(Session::class)->whereKey($session->id)->sole();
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
        $refund = DB::transaction(fn (): object => $this->app->make(Ledger::class)->recordExternalRefund($payment, new Money($amount, $payment->currency), now()->format('Y-m-d'), 'Left early.', null, ActedBy::system()));
        $this->assertNotInstanceOf(Refusal::class, $refund);
    }

    /**
     * Set the figure an instructor is to have for a class, through the operation, with a reason.
     *
     * @param  PersonEarning  $line  A line of the instructor and the class.
     * @param  int  $figure  The figure, in minor units.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  ?string  $key  The idempotency key; a new one when null.
     * @return TestResponse<Response>
     */
    protected function setTo(PersonEarning $line, int $figure, array $as, ?string $key = null): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/personEarnings/'.$line->public_id.'/correct', ['amount' => $this->amount($figure), 'reason' => 'The second hour was cut short.'], [...$as, 'Idempotency-Key' => $key ?? 'change-'.$this->unknownId()->value]);
    }

    /**
     * A class paid all of its fees, its one seat of 2500 paid, its attendance submitted.
     *
     * @return array{0: Session, 1: Person, 2: Registration} The class, its instructor and the seat.
     */
    protected function feeClass(): array
    {
        $session = $this->membersClass(price: 2500, days: 3);
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);
        $this->arrange($session, ['type' => 'feePercent', 'percent' => 100, 'materialsFeeCounts' => false]);
        $seat = $this->paidSeat($session);
        $this->submitLast($session, $teacher);

        return [$session, $teacher, $seat];
    }

    /**
     * A line of a class as the treasurer lists it.
     *
     * @param  Session  $session  The class.
     * @param  PersonEarning  $line  The line.
     * @return array<string, mixed>
     */
    protected function listedLine(Session $session, PersonEarning $line): array
    {
        $found = array_values(array_filter($this->listed($session), static fn (array $item): bool => $item['id'] === $line->public_id));
        $this->assertCount(1, $found);

        return $found[0];
    }

    /**
     * List every line of a class as the treasurer.
     *
     * @param  Session  $session  The class.
     * @return list<array<string, mixed>>
     */
    protected function listed(Session $session): array
    {
        [, $as] = $this->treasurer();

        /** @var list<array<string, mixed>> */
        return (array) $this->callOperation('GET', '/api/v1/personEarnings?sessionId='.$session->public_id, headers: $as)->assertStatus(200)->json('items');
    }
}
