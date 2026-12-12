<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Events\ConcurrentMeetings;
use Tests\Support\TestClock;

/**
 * Two events given meetings in one area at overlapping times, sent at once (docs/design.md EVT-25, R228,
 * R396): each call runs in a process of its own, released together from a gate, so the two truly meet on
 * the real lock of the area's row and the real commit. One is saved; the other waits for it, sees it and
 * is refused with `areaClash`, and saves nothing.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class MeetingsAtOnceTest extends EventsTestCase
{
    public function test_two_events_given_one_area_at_once_save_one(): void
    {
        [, $as] = $this->admin();
        $area = $this->ground->area();
        $category = $this->ground->category();
        $first = $this->events->event('First', [$category], self::elsewhere(), $this->at(9), publish: false);
        $second = $this->events->event('Second', [$category], self::elsewhere(), $this->at(9), publish: false);
        $body = ['meetings' => [['startsAt' => self::iso($this->at(5, 18)), 'endsAt' => self::iso($this->at(5, 21)), 'areas' => [['areaId' => $area->id]]]], 'place' => ['type' => 'area']];

        $responses = $this->sendTogether([$first->public_id, $second->public_id], $body, $as);

        $statuses = array_map(static fn (array $answer): int => $answer[0], $responses);
        sort($statuses);
        $this->assertSame([200, 409], $statuses);
        foreach ($responses as [$status, $answer]) {
            if ($status === 409) {
                $this->assertSame('areaClash', $answer['error']['code'] ?? null);
            }
        }
        $inArea = count(array_filter([$first, $second], fn (Event $event): bool => $this->firstAreaKey($event) === $area->key));
        $this->assertSame(1, $inArea, 'One event holds the area.');
        $this->assertSame(1, $this->stored(EventMeeting::class)->whereIn('event_id', [$first->id, $second->id])->where('starts_at', $this->at(5, 18)->format('Y-m-d H:i:s.uP'))->count());
    }

    /**
     * Give each event its meetings from a process of its own, all released from one gate, and give each
     * answer.
     *
     * @param  list<string>  $eventIds  The events.
     * @param  array<string, mixed>  $body  The call's body.
     * @param  array<string, string>  $headers  Its headers, the token among them.
     * @return list<array{0: int, 1: array<string, mixed>}> Each answer's status and body.
     */
    private function sendTogether(array $eventIds, array $body, array $headers): array
    {
        $gate = 'test.gate:meetings-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $started = [];
        foreach ($eventIds as $index => $eventId) {
            // Each process sends its event's tag, as a client that read it does.
            $call = ['path' => "/api/v1/events/{$eventId}/meetings", 'body' => $body, 'headers' => $this->withTagOfWritten('PUT', "/api/v1/events/{$eventId}/meetings", $body, $headers), 'address' => '2001:db8:51:ff::'.dechex($index + 1), 'gate' => $gate];
            $process = proc_open([PHP_BINARY, '-r', TestClock::carriedInto(ConcurrentMeetings::command($call))], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
            $this->assertIsResource($process);
            $started[] = [$process, $pipes];
        }
        foreach ($started as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A process did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $responses = [];
        foreach ($started as [$process, $pipes]) {
            $printed = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A process failed: {$printed} {$errors}");
            [$status, $json] = explode(' ', $printed, 2) + [1 => ''];
            $decoded = json_decode($json, true);
            $responses[] = [(int) $status, is_array($decoded) ? $decoded : []];
        }

        return $responses;
    }
}
