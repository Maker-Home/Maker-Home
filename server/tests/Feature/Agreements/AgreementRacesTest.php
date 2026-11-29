<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Enums\Catalogue\Permission;
use App\Models\Agreements\AgreementSignature;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Agreements\ConcurrentAgreementCall;
use Tests\Support\Agreements\ConcurrentAgreementWrite;

/**
 * Writes about agreements sent together (docs/design.md AGR-1, AGR-2, MEM-14): each runs in a process of its
 * own, released together from a gate, so they truly meet. A signature that meets a merge of its signer
 * either lands before it and is moved to the person kept, or finds its signer merged and records
 * nothing, so no signature is left on a record that is nobody. A signature of the version an agreement
 * stood at, sent with a new version published, is either recorded before the new version took effect, or
 * refused because a newer version is current: never recorded after it. A signature sent with signing cleared
 * either lands first, and the clear is refused, or finds the document no longer one to sign and writes nothing. A version published twice at once
 * with one idempotency key and one body is done once: each answer that is not the first's is that answer
 * again, or `idempotencyKeyInFlight` while the first is still being done. Two versions published at once from
 * one tag are one published and one refused `changedSinceRead`, never two (API-26).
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
            ['sign', [$merged->public_id, $agreement->public_id]],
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

    public function test_a_signature_sent_with_a_new_version_is_never_recorded_of_the_older_version_after_the_newer_took_effect(): void
    {
        $agreement = $this->agreement();
        $signer = $this->people->person();

        [$signed, $published] = $this->runTogether([
            ['sign', [$signer->public_id, $agreement->public_id]],
            ['publish', [$agreement->public_id]],
        ]);

        $this->assertSame('2', $published);
        $second = $this->stored(DocumentVersion::class)->where('document_id', $agreement->id)->where('number', 2)->sole();
        if ($signed === 'versionNotCurrent') {
            $this->assertSame(0, $this->stored(AgreementSignature::class)->where('person_id', $signer->id)->count(), 'Refused, it recorded nothing.');
        } else {
            $signature = $this->stored(AgreementSignature::class)->where('public_id', $signed)->sole();
            $this->assertSame($this->stored(DocumentVersion::class)->where('document_id', $agreement->id)->where('number', 1)->value('id'), $signature->document_version_id, 'It is of the version read before the gate.');
            $this->assertLessThan($second->created_at, $signature->signed_at, 'A signature of the first version was recorded before the second took effect.');
        }
    }

    public function test_signing_cleared_while_someone_signs_is_cleared_and_the_signature_is_kept_only_when_it_came_first(): void
    {
        $agreement = $this->agreement(holdsMemberships: false);
        $signer = $this->people->person();

        [$signed, $cleared] = $this->runTogether([
            ['sign', [$signer->public_id, $agreement->public_id]],
            ['clear', [$agreement->public_id]],
        ]);

        $signing = $this->stored(Document::class)->whereKey($agreement->id)->value('signing');
        $kept = $this->stored(AgreementSignature::class)->where('person_id', $signer->id)->count();
        $this->assertSame(['cleared', false], [$cleared, $signing], 'Signing is turned off whichever came first.');
        if ($signed === 'unknownReference') {
            $this->assertSame(0, $kept, 'Cleared first, the signature is refused and nothing is written.');
        } else {
            $this->assertSame(1, $kept, 'Signed first, the signature is kept.');
        }
    }

    public function test_a_version_published_twice_at_once_with_one_idempotency_key_is_published_and_announced_once(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        $agreement = $this->agreement();
        $title = $this->currentOf($agreement)->title;
        $call = ['path' => "/api/v1/documents/{$agreement->public_id}/versions", 'body' => ['title' => $title, 'body' => 'The second text.'], 'headers' => [...$this->withTagOf("/api/v1/documents/{$agreement->public_id}", $as), 'Idempotency-Key' => 'publish-'.$this->unknownId()->value]];

        $answers = $this->sendTogether([$call, $call]);

        $this->assertSame([1, 2], $this->stored(DocumentVersion::class)->where('document_id', $agreement->id)->orderBy('number')->pluck('number')->all());
        $this->assertSame(1, DB::table('hook_outbox')->where('name', 'agreement.versionPublished')->whereRaw("ids->>'documentId' = ?", [$agreement->public_id])->count(), 'The new version is announced once.');
        $this->assertOneDone($answers, 'version', 2);
    }

    public function test_two_saves_drawn_from_one_tag_at_once_are_one_saved_and_one_refused_as_changed_since_read(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        $agreement = $this->agreement();
        $title = $this->currentOf($agreement)->title;
        $read = $this->withTagOf("/api/v1/documents/{$agreement->public_id}", $as);
        $calls = [];
        foreach (['One admin\'s text.', 'Another admin\'s text.'] as $text) {
            $calls[] = ['path' => "/api/v1/documents/{$agreement->public_id}/versions", 'body' => ['title' => $title, 'body' => $text], 'headers' => [...$read, 'Idempotency-Key' => 'publish-'.$this->unknownId()->value]];
        }

        $answers = $this->sendTogether($calls);

        $statuses = array_map(static fn (array $answer): int => $answer[0], $answers);
        sort($statuses);
        $this->assertSame([201, 412], $statuses, 'One save is made from the tag, and the other finds the record changed since it was read: never two.');
        $refused = array_values(array_filter($answers, static fn (array $answer): bool => $answer[0] === 412))[0][1];
        $this->assertSame('changedSinceRead', $refused['error']['code'] ?? null);
        $this->assertSame([1, 2], $this->stored(DocumentVersion::class)->where('document_id', $agreement->id)->orderBy('number')->pluck('number')->all());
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
