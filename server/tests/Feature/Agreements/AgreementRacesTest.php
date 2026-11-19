<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Enums\Catalogue\Permission;
use App\Models\Agreements\Agreement;
use App\Models\Agreements\AgreementSignature;
use App\Models\Agreements\AgreementVersion;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Agreements\ConcurrentAgreementCall;
use Tests\Support\Agreements\ConcurrentAgreementWrite;

/**
 * Writes about agreements sent together (docs/design.md AGR-2, MEM-14): each runs in a process of its
 * own, released together from a gate, so they truly meet. A signature that meets a merge of its signer
 * either lands before it and is moved to the person kept, or finds its signer merged and records
 * nothing, so no signature is left on a record that is nobody. Two agreements made at once with one key
 * make one, and the other is told the key is taken, whichever goes first. An agreement made, or a version
 * published, twice at once with one idempotency key and one body is done once: each answer that is not
 * the first's is that answer again, or `idempotencyKeyInFlight` while the first is still being done.
 *
 * Races, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class AgreementRacesTest extends AgreementsTestCase
{
    public function test_a_signature_sent_with_a_merge_of_its_signer_is_left_on_nobody_merged_away(): void
    {
        $agreement = $this->agreement();
        $kept = $this->people->person();
        $merged = $this->people->person();

        [$signed, $merge] = $this->runTogether([
            ['sign', [$merged->public_id, $agreement->key]],
            ['merge', [$kept->public_id, $merged->public_id]],
        ]);

        $this->assertSame('merged', $merge);
        $this->assertSame(0, $this->stored(AgreementSignature::class)->where('person_id', $merged->id)->count(), 'No signature names the person merged away.');
        if ($signed === 'notFound') {
            $this->assertSame(0, $this->stored(AgreementSignature::class)->where('person_id', $kept->id)->count(), 'The signature found its signer merged and recorded nothing.');
        } else {
            $this->assertSame($kept->id, $this->stored(AgreementSignature::class)->where('public_id', $signed)->value('person_id'), 'The signature landed first and the merge moved it.');
        }
    }

    public function test_two_agreements_made_together_with_one_key_make_one_and_tell_the_other_the_key_is_taken(): void
    {
        $key = 'together'.bin2hex(random_bytes(5));

        $answers = $this->runTogether([['create', [$key]], ['create', [$key]]]);

        sort($answers);
        $this->assertSame(['agreementKeyTaken', 'made'], $answers);
        $this->assertSame(1, $this->stored(Agreement::class)->where('key', $key)->count());
    }

    public function test_an_agreement_made_twice_at_once_with_one_idempotency_key_is_made_once(): void
    {
        [, $as] = $this->signedIn([Permission::MembersAgreementManage]);
        $key = 'together'.bin2hex(random_bytes(5));
        $call = ['path' => '/api/v1/agreements', 'body' => ['key' => $key, 'name' => 'Liability waiver', 'text' => 'The words.'], 'headers' => [...$as, 'Idempotency-Key' => 'create-'.$this->unknownId()->value]];

        $answers = $this->sendTogether([$call, $call]);

        $agreement = $this->stored(Agreement::class)->where('key', $key)->sole();
        $this->assertSame(1, $this->stored(AgreementVersion::class)->where('agreement_id', $agreement->id)->count());
        $this->assertOneDone($answers, 'key', $key);
    }

    public function test_a_version_published_twice_at_once_with_one_idempotency_key_is_published_and_announced_once(): void
    {
        [, $as] = $this->signedIn([Permission::MembersAgreementManage]);
        $agreement = $this->agreement();
        $call = ['path' => "/api/v1/agreements/{$agreement->key}/versions", 'body' => ['text' => 'The second text.'], 'headers' => [...$as, 'Idempotency-Key' => 'publish-'.$this->unknownId()->value]];

        $answers = $this->sendTogether([$call, $call]);

        $this->assertSame([1, 2], $this->stored(AgreementVersion::class)->where('agreement_id', $agreement->id)->orderBy('number')->pluck('number')->all());
        $this->assertSame(2, DB::table('hook_outbox')->where('name', 'agreement.versionPublished')->whereRaw("facts->>'agreementKey' = ?", [$agreement->key])->count(), 'The new version is announced once, beside the first.');
        $this->assertOneDone($answers, 'number', 2);
    }

    /**
     * Hold that of some answers to one call sent together, the first is a 201 and each other is the same
     * 201 again or a refusal that the key is still in flight.
     *
     * @param  list<array{0: int, 1: array<string, mixed>}>  $answers  The answers.
     * @param  string  $field  A field of the answer that names what was done.
     * @param  string|int  $value  Its value.
     */
    private function assertOneDone(array $answers, string $field, string|int $value): void
    {
        $made = 0;
        foreach ($answers as [$status, $answer]) {
            if ($status === 201) {
                $this->assertSame($value, $answer[$field] ?? null, 'Each 201 names the one done.');
                $made++;
            } else {
                $this->assertSame(409, $status);
                $this->assertSame('idempotencyKeyInFlight', $answer['error']['code'] ?? null);
            }
        }
        $this->assertGreaterThanOrEqual(1, $made);
    }

    /**
     * Run several writes in processes of their own, released together, and give what each printed, in
     * the order they were given.
     *
     * @param  list<array{0: string, 1: list<string>}>  $writes  Each write and what it is given.
     * @return list<string>
     */
    private function runTogether(array $writes): array
    {
        return $this->startTogether(array_map(
            static fn (array $write): \Closure => static fn (string $gate): string => ConcurrentAgreementWrite::command($write[0], $write[1], $gate),
            $writes,
        ));
    }

    /**
     * Send several calls in processes of their own, released together, and give the status and the
     * decoded body each was answered with, in the order they were given.
     *
     * @param  list<array{path: string, body: array<string, string|null>, headers: array<string, string>}>  $calls  The calls.
     * @return list<array{0: int, 1: array<string, mixed>}>
     */
    private function sendTogether(array $calls): array
    {
        $commands = [];
        foreach ($calls as $sender => $call) {
            $commands[] = static fn (string $gate): string => ConcurrentAgreementCall::command([...$call, 'address' => '2001:db8:17:fe::'.dechex($sender + 1), 'gate' => $gate]);
        }
        $answers = [];
        foreach ($this->startTogether($commands) as $printed) {
            [$status, $json] = explode(' ', $printed, 2) + [1 => ''];
            $decoded = json_decode($json, true);
            $answers[] = [(int) $status, is_array($decoded) ? $decoded : []];
        }

        return $answers;
    }

    /**
     * Start several processes, each from the `php -r` code it is given for the gate, release them
     * together, and give what each printed, in the order they were given.
     *
     * @param  list<\Closure(string): string>  $commands  Each process's code, for the gate.
     * @return list<string>
     */
    private function startTogether(array $commands): array
    {
        $gate = 'test.gate:agreementWrite-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $started = [];
        foreach ($commands as $command) {
            $process = proc_open([PHP_BINARY, '-r', $command($gate)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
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
