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
 * One press of Post sent twice at once posts one announcement and orders one send (docs/design.md MSG-12,
 * API-4): the two calls carry the form's one key, so one runs and the other answers its result or is told the
 * key is still in flight, and never a second announcement, a second blast or a second send.
 */
#[Group('races')]
final class AnnouncementRacesTest extends AnnouncementsTestCase
{
    public function test_one_press_sent_twice_at_once_posts_one_announcement(): void
    {
        // A key stands for its own reauthentication, which a process of its own cannot be given by the test's double.
        $as = KeysAlone::headers(KeysAlone::make($this->app, $this->people, self::ADMIN));
        $title = 'Notice '.$this->unknownId()->value;
        $blasts = DB::table('blasts')->count();
        $call = [
            'body' => ['title' => $title, 'body' => 'Open late.', 'onWebsite' => true, 'channels' => ['email']],
            'headers' => [...$as, 'Idempotency-Key' => 'announcement-'.$this->unknownId()->value],
            'settings' => [SystemSettings::ORGANIZATION_POSTAL_ADDRESS => self::POSTAL, SystemSettings::FRONTEND_ADDRESS => $this->settings->text(SystemSettings::FRONTEND_ADDRESS)],
            'pluginFolder' => $this->folders->root,
        ];

        $answers = $this->sendTogether([$call, $call]);

        $made = array_values((new Announcement)->newQuery()->where('title', $title)->get()->all());
        foreach ($made as $announcement) {
            $this->keep($announcement);
        }
        $this->assertCount(1, $made, 'One announcement, whatever the timing.');
        $this->assertSame($blasts + 1, DB::table('blasts')->count(), 'One blast.');
        $this->assertNotNull($this->blastOf($made[0]->public_id)->send_at, 'Its send is ordered once.');
        $posted = 0;
        foreach ($answers as [$status, $answer]) {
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

    /**
     * Send several posts in processes of their own, released together, and give the status and the
     * decoded body each was answered with, in the order they were given.
     *
     * @param  list<array{body: array<string, mixed>, headers: array<string, string>, settings: array<string, string>, pluginFolder: string}>  $calls  The posts.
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
        $answers = [];
        foreach ($started as [$process, $pipes]) {
            $printed = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A process failed: {$printed} {$errors}");
            $this->assertSame('', $errors);
            [$status, $json] = explode(' ', $printed, 2) + [1 => ''];
            $decoded = json_decode($json, true);
            $answers[] = [(int) $status, is_array($decoded) ? $decoded : []];
        }

        return $answers;
    }
}
