<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Models\Agreements\Agreement;
use App\Models\Agreements\AgreementSignature;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Agreements\ConcurrentAgreementWrite;

/**
 * Writes about agreements sent together (docs/design.md AGR-2, MEM-14): each runs in a process of its
 * own, released together from a gate, so they truly meet. A signature that meets a merge of its signer
 * either lands before it and is moved to the person kept, or finds its signer merged and records
 * nothing, so no signature is left on a record that is nobody. Two agreements made at once with one key
 * make one, and the other is told the key is taken, whichever goes first.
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

    /**
     * Run several writes in processes of their own, released together, and give what each printed, in
     * the order they were given.
     *
     * @param  list<array{0: string, 1: list<string>}>  $writes  Each write and what it is given.
     * @return list<string>
     */
    private function runTogether(array $writes): array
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
        foreach ($writes as [$write, $values]) {
            $process = proc_open([PHP_BINARY, '-r', ConcurrentAgreementWrite::command($write, $values, $gate)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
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
