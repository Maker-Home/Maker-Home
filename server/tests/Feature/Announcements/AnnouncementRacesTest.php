<?php

declare(strict_types=1);

namespace Tests\Feature\Announcements;

use App\Models\Announcements\Announcement;
use App\Support\System\SystemSettings;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Announcements\ConcurrentAnnouncementPost;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * Two calls of the announcements at once (docs/design.md MSG-12, API-4). One press of Post sent twice at once
 * posts one announcement and orders one send: the two calls carry the form's one key, so one runs and the
 * other answers its result or is told the key is still in flight, and never a second announcement, a second
 * broadcast or a second send. A change of a scheduled one beside the send of the broadcasts due at its start either
 * moves the broadcast, with the new words, to the new start before the send reaches it, or comes after the send
 * started and leaves it whole: never a send canceled half done. A retire beside that send either cancels
 * the broadcast before it starts, so nothing is sent then or after, or comes after the send started and leaves
 * it whole.
 */
#[Group('races')]
final class AnnouncementRacesTest extends AnnouncementsTestCase
{
    public function test_one_press_sent_twice_at_once_posts_one_announcement(): void
    {
        // A key stands for its own reauthentication, which a process of its own cannot be given by the test's double.
        $as = KeysAlone::headers(KeysAlone::make($this->app, $this->people, self::ADMIN));
        $title = 'Notice '.$this->unknownId()->value;
        $broadcasts = DB::table('broadcasts')->count();
        $call = [
            'body' => ['title' => $title, 'body' => 'Open late.', 'endsAt' => $this->moment($this->now()->addDay()), 'websiteVisibility' => 'everyone', 'channels' => ['email']],
            'headers' => [...$as, 'Idempotency-Key' => 'announcement-'.$this->unknownId()->value],
            'settings' => [SystemSettings::ORGANIZATION_POSTAL_ADDRESS => self::POSTAL, SystemSettings::FRONTEND_ADDRESS => $this->settings->text(SystemSettings::FRONTEND_ADDRESS)],
            'pluginFolder' => $this->folders->root,
        ];

        $responses = $this->sendTogether([$call, $call]);

        $made = array_values((new Announcement)->newQuery()->where('title', $title)->get()->all());
        foreach ($made as $announcement) {
            $this->keep($announcement);
        }
        $this->assertCount(1, $made, 'One announcement, whatever the timing.');
        $this->assertSame($broadcasts + 1, DB::table('broadcasts')->count(), 'One broadcast.');
        $this->assertNotNull($this->broadcastOf($made[0]->public_id)->send_at, 'Its send is ordered once.');
        $posted = 0;
        foreach ($responses as [$status, $answer]) {
            if ($status === 201) {
                $this->assertSame($made[0]->public_id, $answer['id'] ?? null, 'Each 201 names the one posted.');
                $posted++;
            } else {
                $this->assertSame(409, $status);
                $this->assertSame('idempotencyKeyInFlight', $answer['error']['code'] ?? null);
            }
        }
        $this->assertGreaterThanOrEqual(1, $posted);
    }

    public function test_a_change_beside_the_send_at_the_start_moves_the_broadcast_or_leaves_the_send_whole(): void
    {
        $this->knownMember();
        $as = KeysAlone::headers(KeysAlone::make($this->app, $this->people, self::ADMIN));
        $startsAt = $this->now()->addHour();
        $movedTo = $startsAt->addHour();
        $id = (string) $this->announce($as, ['title' => 'Notice first', 'channels' => ['email'], 'startsAt' => $this->moment($startsAt)])->assertStatus(201)->json('id');
        $path = '/api/v1/announcements/'.$id;
        $tag = (string) $this->callOperation('GET', $path, headers: $as)->assertStatus(200)->json('etag');
        $common = [
            'settings' => [SystemSettings::ORGANIZATION_POSTAL_ADDRESS => self::POSTAL, SystemSettings::FRONTEND_ADDRESS => $this->settings->text(SystemSettings::FRONTEND_ADDRESS)],
            'pluginFolder' => $this->folders->root,
        ];

        [[$changed, $answer]] = $this->sendTogether([
            [...$common, 'method' => 'PATCH', 'path' => $path, 'at' => $this->moment($startsAt->subSecond()), 'body' => ['title' => 'Notice moved', 'startsAt' => $this->moment($movedTo)], 'headers' => [...$as, 'If-Match' => $tag]],
            [...$common, 'sendDue' => true, 'at' => $this->moment($startsAt)],
        ]);

        $broadcast = $this->broadcastOf($id);
        $this->assertNull($broadcast->canceled_at, 'No send is canceled.');
        if ($changed === 200) {
            $this->assertNull($broadcast->started_at, 'The change came first, so the send waits for the new start.');
            $this->assertSame([$movedTo->format('Uu'), 'Notice moved'], [$broadcast->send_at?->format('Uu'), $broadcast->subject]);
            $this->assertSame('Notice moved', $this->announcement($id)->title);
        } else {
            $this->assertSame(400, $changed, 'The send started first, so the start is no longer changed.');
            $this->assertArrayHasKey('startsAt', $answer['error']['fields'] ?? []);
            $this->assertNotNull($broadcast->started_at);
            $this->assertSame(['Notice first', 'Notice first'], [$broadcast->subject, $this->announcement($id)->title], 'The send goes on whole with what it started with.');
        }
    }

    public function test_a_retire_beside_the_send_at_the_start_sends_it_once_or_not_at_all(): void
    {
        $this->knownMember();
        $as = KeysAlone::headers(KeysAlone::make($this->app, $this->people, self::ADMIN));
        $startsAt = $this->now()->addHour();
        $id = (string) $this->announce($as, ['channels' => ['email'], 'startsAt' => $this->moment($startsAt)])->assertStatus(201)->json('id');
        $path = '/api/v1/announcements/'.$id;
        $tag = (string) $this->callOperation('GET', $path, headers: $as)->assertStatus(200)->json('etag');
        $common = [
            'settings' => [SystemSettings::ORGANIZATION_POSTAL_ADDRESS => self::POSTAL, SystemSettings::FRONTEND_ADDRESS => $this->settings->text(SystemSettings::FRONTEND_ADDRESS)],
            'pluginFolder' => $this->folders->root,
            'at' => $this->moment($startsAt),
        ];

        [[$retired]] = $this->sendTogether([
            [...$common, 'method' => 'DELETE', 'path' => $path, 'headers' => [...$as, 'If-Match' => $tag]],
            [...$common, 'sendDue' => true],
        ]);

        $this->assertSame(200, $retired);
        $this->assertNotNull($this->announcement($id)->retired_at);
        $broadcast = $this->broadcastOf($id);
        $this->assertNull($broadcast->canceled_at, 'No send is canceled half done.');
        if ($broadcast->started_at === null) {
            $this->assertNull($broadcast->send_at, 'The retire came first: the broadcast is a draft, and nothing is sent.');
            $this->travelTo($startsAt);
            $this->tick();
            $this->assertNull($broadcast->refresh()->started_at, 'Nor is it sent after.');
        } else {
            $this->assertTrue(DB::table('broadcast_recipients')->where('broadcast_id', $broadcast->id)->exists(), 'The send came first and goes on whole.');
        }
    }

    /**
     * Send several calls in processes of their own, released together, and give the status and the
     * decoded body each was answered with, in the order they were given.
     *
     * @param  list<array{body?: array<string, mixed>, headers?: array<string, string>, method?: string, path?: string, sendDue?: bool, at?: string, settings: array<string, string>, pluginFolder: string}>  $calls  The calls.
     * @return list<array{0: int, 1: array<string, mixed>}>
     */
    private function sendTogether(array $calls): array
    {
        $gate = 'test.gate:announcementPost-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $started = [];
        foreach ($calls as $sender => $call) {
            $command = ConcurrentAnnouncementPost::command([...$call, 'address' => '2001:db8:17:fe::'.dechex($sender + 1), 'gate' => $gate]);
            $process = proc_open([PHP_BINARY, '-r', $command], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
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
            $this->assertSame('', $errors);
            [$status, $json] = explode(' ', $printed, 2) + [1 => ''];
            $decoded = json_decode($json, true);
            $responses[] = [(int) $status, is_array($decoded) ? $decoded : []];
        }

        return $responses;
    }
}
