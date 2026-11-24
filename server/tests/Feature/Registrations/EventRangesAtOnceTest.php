<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Events\EventAudience;
use App\Enums\Events\EventPlaceType;
use App\Listeners\Registrations\CancelRegistrationsOfCanceledEvent;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Registrations\Registration;
use App\Services\Hooks\HookOutbox;
use App\Support\EventGround\AreaFacts;
use App\Support\Events\EventPlaceInput;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Events\ConcurrentMeetings;
use Tests\Support\FakeActorContext;
use Tests\Support\TestClock;

/**
 * Two changes of one run at once (docs/design.md EVT-15, EVT-8, API-28): each call runs in a process of its
 * own, released together from a gate, so the two truly meet on the real locks of the events' rows. Of two
 * cancels of all events named from two events of the run, one cancels the run and the other, whose event
 * has changed since it was read, is refused, run again by the API layer where the database stopped it for
 * a deadlock, and nothing is canceled or refunded twice. A move of the run and a move of one of its events
 * at once each end whole: the one event is moved by both, or the second is refused as changed since read.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class EventRangesAtOnceTest extends RegistrationsTestCase
{
    public function test_two_cancels_of_all_events_from_two_events_of_a_run_cancel_and_refund_each_once(): void
    {
        [$run] = $this->classRun(3);
        $people = [$this->member(), $this->member(), $this->member()];
        $registrations = [];
        foreach ($run as $index => $event) {
            $registrations[] = $this->registrations->registered($event, $people[$index])->registrations[0];
        }
        $this->work();
        [, $as] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $calls = [];
        foreach ([$run[0], $run[2]] as $index => $event) {
            $path = '/api/v1/events/'.$event->public_id.'/cancel';
            $body = ['reason' => 'The room is closed.', 'range' => 'allEvents'];
            $calls[] = ['path' => $path, 'method' => 'POST', 'body' => $body, 'headers' => $this->withTagOfWritten('POST', $path, $body, $as), 'address' => '2001:db8:53:ff::'.dechex($index + 1)];
        }

        $statuses = $this->atOnce($calls);

        $this->assertSame([200, 412], $statuses);
        foreach ($run as $event) {
            $this->assertNotNull($this->stored(Event::class)->whereKey($event->id)->sole()->canceled_at);
            $this->assertSame(1, DB::table('hook_outbox')->where('name', HookName::EventCanceled->value)->whereRaw("ids->>'eventId' = ?", [$event->public_id])->count(), 'Each event is canceled once.');
        }
        $this->fanOut($run);
        foreach ($registrations as $registration) {
            $this->assertNotNull($this->stored(Registration::class)->whereKey($registration->id)->sole()->canceled_at);
            $this->assertSame(1, $this->stored(RefundOrder::class)->where('person_id', $registration->person_id)->count(), 'Each registration is refunded once.');
        }
    }

    public function test_a_move_of_a_run_and_a_move_of_one_of_its_events_at_once_each_end_whole(): void
    {
        [$run, $place] = $this->classRun(3);
        $meetings = array_map(fn (Event $event): EventMeeting => $this->stored(EventMeeting::class)->where('event_id', $event->id)->sole(), $run);
        [, $as] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $calls = [];
        foreach ([[$run[0], $meetings[0], 'allEvents', 1], [$run[2], $meetings[2], 'thisEvent', 2]] as $index => [$event, $meeting, $range, $hours]) {
            $path = '/api/v1/events/'.$event->public_id.'/meetings';
            $body = [
                'meetings' => [['id' => $meeting->public_id, 'startsAt' => $meeting->starts_at->addHours($hours)->utc()->format('Y-m-d\TH:i:s\Z'), 'endsAt' => $meeting->ends_at->addHours($hours)->utc()->format('Y-m-d\TH:i:s\Z')]],
                'place' => ['type' => 'area', 'areaId' => $place->id],
                'reason' => 'The room is being painted.',
                'range' => $range,
            ];
            $calls[] = ['path' => $path, 'method' => 'PUT', 'body' => $body, 'headers' => $this->withTagOfWritten('PUT', $path, $body, $as), 'address' => '2001:db8:54:ff::'.dechex($index + 1)];
        }

        $statuses = $this->atOnce($calls);

        $this->assertContains($statuses, [[200, 200], [200, 412]]);
        $after = array_map(fn (Event $event): array => $this->stored(EventMeeting::class)->where('event_id', $event->id)->get()->all(), $run);
        $this->assertSame([1, 1, 1], array_map('count', $after), 'Each event keeps one meeting.');
        $this->assertTrue($after[0][0]->starts_at->equalTo($meetings[0]->starts_at->addHour()));
        $this->assertTrue($after[1][0]->starts_at->equalTo($meetings[1]->starts_at->addHour()));
        $this->assertTrue($after[2][0]->starts_at->equalTo($meetings[2]->starts_at->addHour()) || $after[2][0]->starts_at->equalTo($meetings[2]->starts_at->addHours(2)));
    }

    /**
     * A run of a class for members at a price, made by a weekly repeat through the API, its first event first.
     *
     * @param  int  $count  How many events it holds.
     * @return array{0: list<Event>, 1: AreaFacts} The run, and its area.
     */
    private function classRun(int $count): array
    {
        $area = $this->ground->area('Range shop');
        $course = $this->ground->membersCourse($this->money(2500), 4);
        $first = $this->events->event('Range class', [$this->category], new EventPlaceInput(EventPlaceType::Area, areaId: $area->id), CarbonImmutable::now()->addDays(2)->startOfHour()->toDateTimeImmutable(), ['courseId' => $course->id, 'audience' => EventAudience::Members]);
        [, $as] = $this->signedIn([Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $this->callOperation('POST', '/api/v1/events/'.$first->public_id.'/repeat', ['recurrence' => ['frequency' => 'weekly', 'count' => $count]], [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])->assertStatus(201);

        return [[$first, ...$this->stored(Event::class)->where('first_of_run_event_id', $first->id)->orderBy('id')->get()->all()], $area];
    }

    /**
     * Send some calls at once, each from a process of its own released from one gate.
     *
     * @param  list<array{path: string, method: string, body: array<string, mixed>, headers: array<string, string>, address: string}>  $calls  The calls.
     * @return list<int> Their statuses, lowest first.
     */
    private function atOnce(array $calls): array
    {
        $gate = 'test.gate:ranges-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $started = [];
        foreach ($calls as $call) {
            $process = proc_open([PHP_BINARY, '-r', TestClock::carriedInto(ConcurrentMeetings::command([...$call, 'gate' => $gate]))], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
            $this->assertIsResource($process);
            $started[] = [$process, $pipes];
        }
        foreach ($started as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A process did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $statuses = [];
        foreach ($started as [$process, $pipes]) {
            $printed = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A process failed: {$printed} {$errors}");
            $statuses[] = (int) explode(' ', $printed, 2)[0];
        }
        sort($statuses);

        return $statuses;
    }

    /**
     * Hand each event's cancel to the registrations part's listener, as a worker does.
     *
     * @param  list<Event>  $events  The events canceled.
     */
    private function fanOut(array $events): void
    {
        $outbox = $this->app->make(HookOutbox::class);
        $listener = $this->app->make(CancelRegistrationsOfCanceledEvent::class);
        foreach ($events as $event) {
            $row = DB::table('hook_outbox')->where('name', HookName::EventCanceled->value)->whereRaw("ids->>'eventId' = ?", [$event->public_id])->sole();
            $found = DB::transaction(static fn (): ?array => $outbox->lockForFanOut((string) $row->public_id));
            $this->assertIsArray($found);
            $this->actors->actingAs(FakeActorContext::job('queuedJob:hookListener'), static function () use ($listener, $found): bool {
                $listener->handle($found['hook']);

                return true;
            });
        }
    }
}
