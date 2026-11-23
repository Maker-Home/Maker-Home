<?php

declare(strict_types=1);

namespace Tests\Feature\Areas;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Events\EventPlaceType;
use App\Enums\Events\EventRegistration;
use App\Models\Areas\Area as AreaRecord;
use App\Models\Events\Event;
use App\Models\Events\EventAccessArea;
use App\Models\Events\EventMeeting;
use App\Support\Events\EventPlaceInput;
use Carbon\CarbonImmutable;
use Database\Fixtures\EventCategoryFixture;
use Database\Fixtures\EventFixture;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Areas\ConcurrentAreaRetire;

/**
 * A tool, a piece of hardware located at the area, or an area inside it, moved to another area while the
 * area it was in is retired, each in a process of its own (docs/design.md ACC-29, HW-5): the retiring locks
 * what it moves as it lists it, and the tree for an area, so the move waits for it, and what was moved ends
 * where the move put it, never pulled back out of an area the retiring did not name. An event put in the
 * area while it is retired takes the area's row before it reads it, so it waits for the retiring and is
 * refused, and is never left in a retired area; so does an access given the area. The retiring waits at
 * a gate once it has listed what moves; the test lets it go once the move is either done or waiting on a
 * lock. An event already in the area, saved through the API while the area is retired through it, takes
 * the event's row and then the area's, the other way round from the retiring: the test holds the area's
 * row until both wait on it, the database ends one of the two for the deadlock, its transaction step runs
 * it again, and both end with the event in the area that takes it.
 *
 * Races, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class RetireWhileToolMovesTest extends AreasTestCase
{
    public function test_a_tool_moved_away_while_its_area_is_retired_stays_where_it_was_moved(): void
    {
        $admin = $this->manager();
        $shop = $this->area($admin['headers']);
        $moveTo = $this->area($admin['headers']);
        $elsewhere = $this->area($admin['headers']);
        $tool = $this->tool($admin['headers'], $shop);

        $this->assertSame(['done', 'done'], $this->moveWhileRetired($shop, $moveTo, 'moveTool', $tool, $elsewhere, '%tools%'));

        $this->assertSame($elsewhere, $this->callOperation('GET', '/api/v1/tools/'.$tool, headers: $admin['headers'])->json('area.id'), 'The tool stays where its own move put it.');
        $this->assertNotNull($this->callOperation('GET', '/api/v1/areas/'.$shop, headers: $admin['headers'])->json('retiredAt'));
    }

    public function test_a_piece_of_hardware_moved_away_while_its_area_is_retired_stays_where_it_was_moved(): void
    {
        $admin = $this->manager();
        $shop = $this->area($admin['headers']);
        $moveTo = $this->area($admin['headers']);
        $elsewhere = $this->area($admin['headers']);
        $reader = $this->addReader($admin['headers']);
        $this->locate($admin['headers'], $reader['id'], 'area', $shop)->assertStatus(200);

        $this->assertSame(['done', 'done'], $this->moveWhileRetired($shop, $moveTo, 'moveHardware', $reader['id'], $elsewhere, '%hardware%'));

        $this->assertSame($elsewhere, $this->callOperation('GET', '/api/v1/hardware/'.$reader['id'], headers: $admin['headers'])->json('location.id'), 'The piece stays where its own move put it.');
        $this->assertNotNull($this->callOperation('GET', '/api/v1/areas/'.$shop, headers: $admin['headers'])->json('retiredAt'));
    }

    public function test_an_area_moved_away_while_the_area_it_is_inside_is_retired_stays_where_it_was_moved(): void
    {
        $admin = $this->manager();
        $shop = $this->area($admin['headers']);
        $moveTo = $this->area($admin['headers']);
        $elsewhere = $this->area($admin['headers']);
        $room = $this->area($admin['headers'], $shop);

        $this->assertSame(['done', 'done'], $this->moveWhileRetired($shop, $moveTo, 'moveArea', $room, $elsewhere, '%advisory_xact_lock%'));

        $this->assertSame($elsewhere, $this->callOperation('GET', '/api/v1/areas/'.$room, headers: $admin['headers'])->json('parent.id'), 'The area stays where its own move put it.');
        $this->assertNotNull($this->callOperation('GET', '/api/v1/areas/'.$shop, headers: $admin['headers'])->json('retiredAt'));
    }

    public function test_an_event_put_in_the_area_while_it_is_retired_waits_for_the_retiring_and_is_refused_never_left_in_the_retired_area(): void
    {
        $admin = $this->manager();
        $shop = $this->area($admin['headers']);
        $moveTo = $this->area($admin['headers']);
        $elsewhere = $this->area($admin['headers']);
        $event = $this->app->make(EventFixture::class)->event('Event '.$this->ids->next()->value, [$this->app->make(EventCategoryFixture::class)->category()], new EventPlaceInput(EventPlaceType::Area, $elsewhere), CarbonImmutable::now()->addDays(3)->toDateTimeImmutable(), ['registration' => EventRegistration::None]);

        $this->assertSame(['done', 'unknownReference'], $this->moveWhileRetired($shop, $moveTo, 'moveEvent', $event->public_id, $shop, '%areas%'), 'The save reads the area retired once the retiring is done.');

        $this->assertSame($this->stored(AreaRecord::class)->where('public_id', $elsewhere)->firstOrFail()->id, $this->stored(Event::class)->whereKey($event->id)->firstOrFail()->area_id);
    }

    public function test_an_access_given_the_area_while_it_is_retired_waits_for_the_retiring_and_is_refused_never_left_naming_the_retired_area(): void
    {
        $admin = $this->manager();
        $shop = $this->area($admin['headers']);
        $moveTo = $this->area($admin['headers']);
        $elsewhere = $this->area($admin['headers']);
        $event = $this->app->make(EventFixture::class)->event('Event '.$this->ids->next()->value, [$this->app->make(EventCategoryFixture::class)->category()], new EventPlaceInput(EventPlaceType::Area, $elsewhere), CarbonImmutable::now()->addDays(3)->toDateTimeImmutable(), ['registration' => EventRegistration::None]);

        $this->assertSame(['done', 'unknownReference'], $this->moveWhileRetired($shop, $moveTo, 'setEventAccess', $event->public_id, $shop, '%areas%'), 'The save reads the area retired once the retiring is done.');

        $this->assertSame(0, $this->stored(EventAccessArea::class)->where('event_id', $event->id)->count(), 'No access names the retired area.');
    }

    public function test_an_event_already_in_the_area_saved_while_the_area_is_retired_meets_it_the_other_way_round_and_the_one_ended_runs_again(): void
    {
        $admin = $this->admin([Area::Access->value => Level::Manage, Area::Events->value => Level::Manage]);
        $shop = $this->area($admin['headers']);
        $moveTo = $this->area($admin['headers']);
        $start = CarbonImmutable::now()->utc()->addDays(3)->startOfMinute();
        $event = $this->app->make(EventFixture::class)->event('Event '.$this->ids->next()->value, [$this->app->make(EventCategoryFixture::class)->category()], new EventPlaceInput(EventPlaceType::Area, $shop), $start->toDateTimeImmutable(), ['registration' => EventRegistration::None]);
        $meeting = $this->stored(EventMeeting::class)->where('event_id', $event->id)->firstOrFail();
        $body = ['meetings' => [['id' => $meeting->public_id, 'startsAt' => $start->addHour()->format('Y-m-d\TH:i:s\Z'), 'endsAt' => $start->addHours(3)->format('Y-m-d\TH:i:s\Z')]], 'place' => ['type' => 'area', 'areaId' => $shop], 'reason' => 'An hour later.'];
        $retire = ['DELETE', '/api/v1/areas/'.$shop.'?moveTo='.$moveTo];
        $save = ['PUT', '/api/v1/events/'.$event->public_id.'/meetings'];
        $retireHeaders = $this->withTagOfWritten($retire[0], $retire[1], null, $admin['headers']);
        $saveHeaders = $this->withTagOfWritten($save[0], $save[1], $body, $admin['headers']);
        // The test holds the area's row, so the retiring waits for it first, then the save, which has taken
        // the event's row by its version check, waits behind it.
        $gatekeeper = $this->connect();
        $gatekeeper->beginTransaction();
        $gatekeeper->prepare('SELECT id FROM areas WHERE public_id = ? FOR UPDATE')->execute([$shop]);

        $retiring = $this->startRequest($retire[0], $retire[1], $retireHeaders, null);
        $this->assertSame("ready\n", fgets($retiring[1][1]));
        $this->waitUntilWaiting($gatekeeper, $retiring[1][1], 1);
        $saving = $this->startRequest($save[0], $save[1], $saveHeaders, $body);
        $this->assertSame("ready\n", fgets($saving[1][1]));
        $this->waitUntilWaiting($gatekeeper, $saving[1][1], 2);
        $gatekeeper->commit();
        [$retired, $saved] = [explode(' ', $this->finish($retiring)), explode(' ', $this->finish($saving))];

        $this->assertSame('200', $retired[0], 'The retiring ends, at once or run again.');
        $this->assertContains($saved[0].' '.$saved[1], ['200 ', '412 changedSinceRead'], 'The save ends, at once or, run again after the retiring, refused for the event changed since its read.');
        $this->assertGreaterThan(0, (int) $retired[2] + (int) $saved[2], 'One of the two was ended by the database and run again.');
        $this->assertSame($this->stored(AreaRecord::class)->where('public_id', $moveTo)->firstOrFail()->id, $this->stored(Event::class)->whereKey($event->id)->firstOrFail()->area_id, 'The event is held in the area that takes it.');
    }

    /**
     * Start one process that makes one call of the API.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  array<string, string>  $headers  The headers.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @return array{0: resource, 1: array<int, resource>}
     */
    private function startRequest(string $method, string $uri, array $headers, ?array $body): array
    {
        $process = proc_open([PHP_BINARY, '-r', ConcurrentAreaRetire::requestCommand($method, $uri, $headers, $body)], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
        $this->assertIsResource($process);

        return [$process, $pipes];
    }

    /**
     * Wait until so many other sessions of the run's database wait on a lock in a statement over the areas.
     *
     * @param  \PDO  $gatekeeper  The test's own connection.
     * @param  resource  $output  What the call last started prints, which must print nothing yet.
     * @param  int  $count  How many.
     */
    private function waitUntilWaiting(\PDO $gatekeeper, mixed $output, int $count): void
    {
        $waiting = $gatekeeper->prepare("SELECT count(*) FROM pg_stat_activity WHERE datname = ? AND wait_event_type = 'Lock' AND query ILIKE '%areas%'");
        for ($tries = 0; $tries < 600; $tries++) {
            // The test's connection holds a transaction open, in which the activity read is kept as first seen.
            $gatekeeper->query('SELECT pg_stat_clear_snapshot()');
            $waiting->execute([DB::connection()->getDatabaseName()]);
            if ((int) $waiting->fetchColumn() >= $count) {
                return;
            }
            $read = [$output];
            $none = [];
            if (stream_select($read, $none, $none, 0, 100000) === 1) {
                $this->fail('The call ended before it waited on the area.');
            }
        }
        $this->fail('The calls did not wait on the area.');
    }

    /**
     * Retire an area in one process and move something out of it in another, the retiring held at the
     * gate once it has listed what moves until the move is done or waiting on a lock.
     *
     * @param  string  $areaId  The area retired.
     * @param  string  $moveTo  The area that takes what is inside.
     * @param  string  $act  `moveTool`, `moveHardware` or `moveArea`.
     * @param  string  $recordId  The tool, piece or area moved.
     * @param  string  $toId  Its new area.
     * @param  string  $waitsOn  A pattern of the statement the move waits in, as a lock held by the retiring stops it.
     * @return array{0: string, 1: string} What the retiring and the move printed.
     */
    private function moveWhileRetired(string $areaId, string $moveTo, string $act, string $recordId, string $toId, string $waitsOn): array
    {
        $gate = 'test.gate:retire-'.bin2hex(random_bytes(4));
        $gatekeeper = $this->connect();
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);

        $retiring = $this->start('retire', $gate, $areaId, $moveTo);
        $this->assertSame("listed\n", fgets($retiring[1][1]), 'The retiring did not list what moves.');
        $moving = $this->start($act, $gate, $recordId, $toId);
        $this->assertSame("ready\n", fgets($moving[1][1]), 'The move did not get ready.');
        $this->waitUntilDoneOrWaiting($gatekeeper, $moving[1][1], $waitsOn);
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);

        return [$this->finish($retiring), $this->finish($moving)];
    }

    /**
     * A connection of the test's own to the run's database, outside the test's transaction.
     */
    private function connect(): \PDO
    {
        return new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
    }

    /**
     * Start one process.
     *
     * @param  string  $act  `retire`, `moveTool`, `moveHardware` or `moveArea`.
     * @param  string  $gate  The gate a retiring waits at.
     * @param  string  $recordId  The area retired, or the tool, piece or area moved.
     * @param  string  $toId  The area that takes what is inside, or the new area of what is moved.
     * @return array{0: resource, 1: array<int, resource>}
     */
    private function start(string $act, string $gate, string $recordId, string $toId): array
    {
        $process = proc_open([PHP_BINARY, '-r', ConcurrentAreaRetire::command($act, $gate, $recordId, $toId)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
        $this->assertIsResource($process);

        return [$process, $pipes];
    }

    /**
     * Wait until the move has printed its outcome, or another session of the run's database waits on a
     * lock in the statement named, as the move does on what the retiring locked.
     *
     * @param  \PDO  $gatekeeper  The test's own connection.
     * @param  resource  $output  What the move prints.
     * @param  string  $waitsOn  A pattern of the statement the move waits in.
     */
    private function waitUntilDoneOrWaiting(\PDO $gatekeeper, mixed $output, string $waitsOn): void
    {
        $waiting = $gatekeeper->prepare("SELECT count(*) FROM pg_stat_activity WHERE datname = ? AND wait_event_type = 'Lock' AND query ILIKE ?");
        for ($tries = 0; $tries < 600; $tries++) {
            $read = [$output];
            $none = [];
            if (stream_select($read, $none, $none, 0, 100000) === 1) {
                return;
            }
            $waiting->execute([DB::connection()->getDatabaseName(), $waitsOn]);
            if ((int) $waiting->fetchColumn() > 0) {
                return;
            }
        }
        $this->fail('The move neither finished nor waited.');
    }

    /**
     * Wait for a process to end and give what it printed.
     *
     * @param  array{0: resource, 1: array<int, resource>}  $started  The process and its pipes.
     */
    private function finish(array $started): string
    {
        [$process, $pipes] = $started;
        $outcome = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), "A process failed: {$outcome} {$errors}");
        $this->assertSame('', $errors);

        return $outcome;
    }
}
