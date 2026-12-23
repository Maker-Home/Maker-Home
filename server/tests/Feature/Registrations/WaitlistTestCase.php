<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Sessions\WaitlistMode;
use App\Jobs\Registrations\SendWaitlistNotice;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Registrations\SessionWaitlistEntry;
use App\Models\Sessions\Session;
use App\Services\Registrations\Waitlists;
use App\Support\Sessions\WaitlistSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeActorContext;
use Tests\Support\MailingLists\QueuedJobWithId;

/**
 * The base of the tests of events' waitlists (EVT-31).
 *
 * It gives each test a full class, joining its list as a visitor or a member, the job's run, and the notices it pushed,
 * sent as a worker would. The organization's default way is set to the offer in turn, which most of the tests are
 * about; a test of everyone told sets it back, or names the way on its session.
 */
abstract class WaitlistTestCase extends SessionPurchasesTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings->set(WaitlistSettings::MODE, WaitlistMode::InTurn->value);
    }

    /**
     * A class for everyone whose seats are all taken by members registered.
     *
     * @param  int  $seats  Its seats.
     * @param  int  $price  The nonmember's price, in minor units.
     * @return array{0: Session, 1: list<Registration>} The class, and the registrations that fill it.
     */
    protected function fullClass(int $seats = 1, int $price = 4000): array
    {
        $session = $this->openClass(seats: $seats, nonmember: $price, member: $price);
        $made = [];
        for ($seat = 0; $seat < $seats; $seat++) {
            $made[] = $this->registrations->registered($session, $this->member())->registrations[0];
        }
        $this->work();

        return [$session, $made];
    }

    /**
     * Join a session's waitlist through the operation.
     *
     * @param  Session  $session  The session.
     * @param  array<string, mixed>  $body  The body.
     * @param  array<string, string>  $headers  Who calls; nobody signed in where none.
     * @return TestResponse<Response>
     */
    protected function join(Session $session, array $body, array $headers = []): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/waitlistEntries', $body, [...$headers, 'Idempotency-Key' => 'join-'.self::idempotencyKey()]);
    }

    /**
     * A visitor's body: an address of the test's own.
     *
     * @param  int  $quantity  The seats wanted.
     * @return array<string, mixed>
     */
    protected function visitor(int $quantity = 1): array
    {
        return ['email' => 'waiting-'.bin2hex(random_bytes(4)).'@example.org', 'quantity' => $quantity];
    }

    /**
     * A place as stored, by its id.
     *
     * @param  string  $id  Its public id.
     */
    protected function entry(string $id): SessionWaitlistEntry
    {
        $entry = $this->stored(SessionWaitlistEntry::class)->where('public_id', $id)->sole();
        $this->assertInstanceOf(SessionWaitlistEntry::class, $entry);

        return $entry;
    }

    /**
     * Run the job once, as the schedule would.
     */
    protected function offerSeats(): void
    {
        $this->actors->actingAs(FakeActorContext::job('registrations.offerWaitlistSeats'), function (): bool {
            $this->app->make(Waitlists::class)->runAll();

            return true;
        });
    }

    /**
     * Run each notice of the waitlist pushed, as a worker would, and take it off the queue.
     *
     * @return int How many were run.
     */
    protected function sendNotices(): int
    {
        $run = 0;
        foreach (DB::table('jobs')->where('payload', 'like', '%SendWaitlistNotice%')->orderBy('id')->get() as $row) {
            $command = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $job = is_string($command) ? unserialize($command, ['allowed_classes' => [SendWaitlistNotice::class]]) : null;
            DB::table('jobs')->where('id', $row->id)->delete();
            if (! $job instanceof SendWaitlistNotice) {
                continue;
            }
            $job->setJob(new QueuedJobWithId('job-'.$this->unknownId()->value));
            $this->actors->actingAs(FakeActorContext::job('queuedJob:sendWaitlistNotice'), function () use ($job): bool {
                $this->app->call([$job, 'handle']);

                return true;
            });
            $run++;
        }

        return $run;
    }

    /**
     * Cancel a registration as its person would, freeing its seat.
     *
     * @param  Registration  $registration  The registration.
     */
    protected function cancelOne(Registration $registration): void
    {
        $person = $this->stored(Person::class)->whereKey($registration->person_id)->sole();
        $this->assertInstanceOf(Person::class, $person);
        $this->registrations->canceled($registration, $person);
    }
}
