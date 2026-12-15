<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Enums\Access\AccessAction;
use App\Enums\Sessions\SessionPlaceType;
use App\Enums\Sessions\SessionRegistration;
use App\Models\Access\AccessRecord;
use App\Models\Areas\Area as Place;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Sessions\Session;
use App\Services\Sessions\SessionRepository;
use App\Support\Sessions\SessionAccess;
use App\Support\Sessions\SessionPlaceInput;
use Carbon\CarbonImmutable;
use Database\Fixtures\CategoryFixture;
use Database\Fixtures\SessionFixture;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Areas\AreasTestCase;
use Tests\Support\Access\ConcurrentStateRead;

/**
 * Two reads of one reader's own state at the same moment, each in a process of its own, released together
 * from a gate (docs/design.md EVT-39, ACC-13, HW-7): both answer the door unlocked until the same moment,
 * and the access record holds one entry for it, since the second read waits on the key's lock and finds
 * the first's entry once it commits.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class TwoStateReadsAtOnceTest extends AreasTestCase
{
    public function test_two_state_reads_at_once_answer_alike_and_write_one_entry(): void
    {
        $as = $this->manager()['headers'];
        $door = $this->area($as);
        $reader = $this->reader($as);
        $this->locate($as, $reader['id'], 'area', $door)->assertStatus(200);
        $doorKey = $this->stored(Place::class)->where('public_id', $door)->firstOrFail()->id;
        // The other processes read the running clock, so the span is around now and long enough to hold them.
        $opens = CarbonImmutable::now()->utc()->subMinutes(10)->startOfSecond();
        $session = $this->app->make(SessionFixture::class)->event('Door night', [$this->app->make(CategoryFixture::class)->category()], new SessionPlaceInput(SessionPlaceType::Elsewhere, words: 'Sample bench'), $opens->addMinutes(15)->toDateTimeImmutable(), ['registration' => SessionRegistration::None]);
        $this->assertInstanceOf(Session::class, $this->app->make(SessionRepository::class)->setAccess($session, new SessionAccess([$doorKey], [], 900, 900, false, [$doorKey => 3600])));
        $key = $this->stored(IntegrationKey::class)->whereNull('revoked_at')->whereIn('hardware_id', DB::table('hardware')->select('id')->where('public_id', $reader['id']))->sole();

        $responses = $this->together(['key' => $reader['key'], 'address' => $this->address], 2);

        $untils = [];
        foreach ($responses as $answer) {
            [$status, $body] = explode(' ', $answer, 2);
            $this->assertSame('200', $status, $body);
            $read = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            $this->assertIsArray($read);
            $this->assertIsArray($read['hardware'] ?? null);
            $this->assertIsString($read['hardware']['unlockedUntil'] ?? null);
            $untils[] = CarbonImmutable::parse($read['hardware']['unlockedUntil'])->getTimestamp();
        }
        $this->assertSame([$opens->addHour()->getTimestamp(), $opens->addHour()->getTimestamp()], $untils);
        $entries = $this->stored(AccessRecord::class)->where('integration_key_id', $key->id)->where('action', AccessAction::Unlock->value)->get()->all();
        $this->assertCount(1, $entries, 'One entry for the reader and the span.');
        $this->assertSame($session->id, $entries[0]->session_id);
    }

    /**
     * Read a key's state from several processes at once, released from one gate.
     *
     * @param  array{key: string, address: string}  $call  The read.
     * @param  int  $times  How many processes read it.
     * @return list<string> Each process's status and body.
     */
    private function together(array $call, int $times): array
    {
        $gate = 'test.gate:stateRead-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $readers = [];
        for ($i = 0; $i < $times; $i++) {
            $process = proc_open(
                [PHP_BINARY, '-r', ConcurrentStateRead::command([...$call, 'gate' => $gate])],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 3),
            );
            $this->assertIsResource($process);
            $readers[] = [$process, $pipes];
        }
        foreach ($readers as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A reader did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $responses = [];
        foreach ($readers as [$process, $pipes]) {
            $outcome = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A reader failed: {$outcome} {$errors}");
            $this->assertSame('', $errors);
            $responses[] = $outcome;
        }

        return $responses;
    }
}
