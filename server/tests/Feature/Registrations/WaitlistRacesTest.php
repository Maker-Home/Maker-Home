<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Models\Events\Event;
use App\Models\Registrations\EventWaitlistEntry;
use App\Services\Events\EventBook;
use App\Support\Events\EventInput;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Registrations\ConcurrentEventPurchase;
use Tests\Support\Registrations\ConcurrentWaitlistAccept;
use Tests\Support\Registrations\ConcurrentWaitlistRun;
use Tests\Support\TestClock;

/**
 * An event's waitlist met by things sent together (docs/design.md EVT-31, EVT-6): each in a process of its
 * own, released together from a gate. Of two places holding one seat offered to everyone at once, one
 * takes it and the other is told it is no longer held; and a visitor buying while the job offers the seat
 * is refused, since the seat is the waitlist's while anyone waits.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class WaitlistRacesTest extends WaitlistTestCase
{
    public function test_of_two_places_offered_one_seat_together_taking_it_at_once_one_holds_it(): void
    {
        [$event, [$registration]] = $this->fullClass();
        $this->closesSoon($event);
        $first = (string) $this->join($event, $this->visitor())->assertStatus(201)->json('id');
        $second = (string) $this->join($event, $this->visitor())->assertStatus(201)->json('id');
        $this->cancelOne($registration);
        $this->offerSeats();
        $this->assertTrue($this->entry($first)->offer_shared);
        $this->assertTrue($this->entry($second)->offer_shared);
        $gate = 'test.gate:waitlistShared-'.bin2hex(random_bytes(4));

        $answers = $this->runTogether($gate, [
            ConcurrentWaitlistAccept::command($first, self::CURRENCY, $gate),
            ConcurrentWaitlistAccept::command($second, self::CURRENCY, $gate),
        ]);

        $sorted = $answers;
        sort($sorted);
        $this->assertSame(['held', 'offerRanOut'], $sorted);
        $this->assertSame(1, $this->stored(EventWaitlistEntry::class)->whereIn('public_id', [$first, $second])->where('ended_as', 'accepted')->count());
    }

    public function test_a_visitor_buying_while_the_job_offers_the_seat_is_refused(): void
    {
        [$event, [$registration]] = $this->fullClass();
        // The job runs in a process of its own, which reads the organization's settings and not this test's, so the
        // event states its own way.
        [, $admin] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$event->public_id, ['waitlistMode' => 'inTurn'], [...$admin, 'Idempotency-Key' => 'change-'.$this->unknownId()->value])->assertStatus(200);
        $id = (string) $this->join($event, $this->visitor())->assertStatus(201)->json('id');
        $this->cancelOne($registration);
        $gate = 'test.gate:waitlistRun-'.bin2hex(random_bytes(4));
        $tail = bin2hex(random_bytes(4));

        $answers = $this->runTogether($gate, [
            ConcurrentEventPurchase::command($event->public_id, "visitor-{$tail}@example.org", '192.0.2.30', self::CURRENCY, $gate),
            ConcurrentWaitlistRun::command(self::CURRENCY, $gate),
        ]);

        $this->assertSame(['eventFull', 'ran'], $answers);
        $this->assertNotNull($this->entry($id)->offer_expires_at, 'The seat is offered to the place.');
    }

    /**
     * Close the event's registration two hours from now, inside the time every place is offered together.
     *
     * @param  Event  $event  The event.
     */
    private function closesSoon(Event $event): void
    {
        $this->assertInstanceOf(Event::class, $this->app->make(EventBook::class)->change($event, new EventInput(['registrationClosesAt'], registrationClosesAt: CarbonImmutable::now()->addHours(2)->toDateTimeImmutable())));
    }

    /**
     * Run several processes at once, each held at the gate until all are ready, and give what each printed.
     *
     * @param  string  $gate  The session lock each waits at.
     * @param  list<string>  $commands  The `php -r` code of each.
     * @return list<string> In the order of the commands.
     */
    private function runTogether(string $gate, array $commands): array
    {
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $started = [];
        foreach ($commands as $command) {
            $process = proc_open([PHP_BINARY, '-r', TestClock::carriedInto($command)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
            $this->assertIsResource($process);
            $started[] = [$process, $pipes];
        }
        foreach ($started as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A process did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $answers = [];
        foreach ($started as [$process, $pipes]) {
            $answer = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A process failed: {$answer} {$errors}");
            $this->assertSame('', $errors);
            $answers[] = $answer;
        }

        return $answers;
    }
}
