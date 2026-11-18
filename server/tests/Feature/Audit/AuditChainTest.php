<?php

declare(strict_types=1);

namespace Tests\Feature\Audit;

use App\Contracts\ActorContext;
use App\Services\Audit\AuditChainVerifier;
use App\Services\Audit\AuditFingerprinter;
use App\Support\Audit\ChainVerdict;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedThing;
use Tests\Support\Audit\AuditTestTables;
use Tests\Support\Audit\ConcurrentAuditWriter;
use Tests\Support\Audit\Things;
use Tests\Support\FakeActorContext;
use Tests\TestCase;

/**
 * The trail is one chain, each entry carrying the fingerprint of the one before, and a walk of it finds
 * a changed or a missing entry (docs/design.md AUD-6).
 *
 * The tampering here is done the way only someone with the database's own access could: on the
 * connection's raw handle, with the refusing triggers switched off, inside a transaction that is rolled
 * back, so the run's trail is whole again afterwards.
 */
final class AuditChainTest extends TestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        AuditTestTables::ensure();
        $this->app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
    }

    public function test_the_trail_as_written_is_one_unbroken_chain(): void
    {
        $this->makeEntries(3);

        $verdict = $this->app->make(AuditChainVerifier::class)->verify();

        $this->assertTrue($verdict->isWhole(), (string) $verdict->reason);
        $this->assertSame(DB::table('audit_entries')->count(), $verdict->entriesChecked);
    }

    public function test_a_changed_entry_is_found_where_it_was_changed(): void
    {
        $this->makeEntries(3);
        $place = (int) DB::table('audit_entries')->max('sequence') - 1;

        $verdict = $this->tampered("UPDATE audit_entries SET changes = '[]' WHERE sequence = {$place}");

        $this->assertFalse($verdict->isWhole());
        $this->assertSame($place, $verdict->brokenAt);
        $this->assertStringContainsString('was changed', (string) $verdict->reason);
    }

    public function test_a_missing_entry_is_found_at_the_place_it_left(): void
    {
        $this->makeEntries(3);
        $place = (int) DB::table('audit_entries')->max('sequence') - 1;

        $verdict = $this->tampered("DELETE FROM audit_entries WHERE sequence = {$place}");

        $this->assertSame($place, $verdict->brokenAt);
        $this->assertStringContainsString('missing', (string) $verdict->reason);
    }

    public function test_an_entry_changed_and_given_a_correct_fingerprint_breaks_the_link_to_the_next(): void
    {
        $this->makeEntries(3);
        $place = (int) DB::table('audit_entries')->max('sequence') - 1;
        $row = (array) DB::table('audit_entries')->where('sequence', $place)->first();
        $row['changes'] = '[]';
        $fingerprint = $this->app->make(AuditFingerprinter::class)->fingerprint($row);

        $verdict = $this->tampered("UPDATE audit_entries SET changes = '[]', fingerprint = '{$fingerprint}' WHERE sequence = {$place}");

        $this->assertSame($place + 1, $verdict->brokenAt);
        $this->assertStringContainsString('does not follow', (string) $verdict->reason);
    }

    public function test_a_chain_longer_than_one_chunk_is_walked_whole(): void
    {
        $this->makeEntries(3);
        $verifier = new AuditChainVerifier($this->app->make(ConnectionResolverInterface::class), $this->app->make(AuditFingerprinter::class), 2);

        $verdict = $verifier->verify();
        $broken = $this->tampered('UPDATE audit_entries SET action = \'deleted\' WHERE sequence = '.((int) DB::table('audit_entries')->max('sequence')), $verifier);

        $this->assertTrue($verdict->isWhole(), (string) $verdict->reason);
        $this->assertSame(DB::table('audit_entries')->count(), $verdict->entriesChecked);
        $this->assertSame((int) DB::table('audit_entries')->max('sequence'), $broken->brokenAt);
    }

    public function test_two_processes_committing_at_once_land_in_one_unbroken_chain(): void
    {
        $before = DB::table('audit_entries')->count();
        $label = 'race-'.bin2hex(random_bytes(4));
        $gate = 'test.gate:'.$label;
        $transactions = 25;
        $gatekeeper = $this->otherConnection();
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $writers = [];
        foreach (['left', 'right'] as $side) {
            $process = proc_open(
                [PHP_BINARY, '-r', ConcurrentAuditWriter::command("{$label}-{$side}", $transactions, $gate, $label.'-'.($side === 'left' ? 'right' : 'left'))],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 3),
            );
            $this->assertIsResource($process);
            $writers[$side] = [$process, $pipes];
        }
        foreach ($writers as $side => [$process, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), "The {$side} writer did not get ready.");
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        foreach ($writers as $side => [$process, $pipes]) {
            $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "The {$side} writer failed: {$output}");
            $this->assertSame('', $output);
        }

        $this->assertSame($before + 2 * $transactions * 3, DB::table('audit_entries')->count());
        $verdict = $this->app->make(AuditChainVerifier::class)->verify();
        $this->assertTrue($verdict->isWhole(), (string) $verdict->reason);
        $this->assertSame((int) DB::table('audit_entries')->max('sequence'), DB::table('audit_entries')->count());
        $this->assertGreaterThan(1, $this->turnsBetween($label), 'The two writers never committed in between each other.');
    }

    /**
     * How many times the chain passes from one writer's entries to the other's.
     *
     * @param  string  $label  The race's label.
     */
    private function turnsBetween(string $label): int
    {
        $sides = DB::table('audit_entries')
            ->join('audit_test_things', 'audit_test_things.public_id', '=', 'audit_entries.record_public_id')
            ->where('audit_test_things.name', 'like', $label.'-%')
            ->orderBy('audit_entries.sequence')
            ->pluck('audit_test_things.name')
            ->map(static fn (mixed $name): bool => str_contains((string) $name, '-left-'))
            ->all();
        $turns = 0;
        foreach (array_keys($sides) as $index) {
            if ($index > 0 && $sides[$index] !== $sides[$index - 1]) {
                $turns++;
            }
        }

        return $turns;
    }

    /**
     * Make some records, one transaction each.
     *
     * @param  int  $count  How many.
     */
    private function makeEntries(int $count): void
    {
        for ($index = 0; $index < $count; $index++) {
            DB::transaction(fn (): AuditedThing => Things::create(['name' => 'chained-'.$index]));
        }
    }

    /**
     * A connection of its own to the run's database, as another process would have.
     */
    private function otherConnection(): \PDO
    {
        return new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
    }

    /**
     * Walk the chain after one tampering statement, then undo it.
     *
     * @param  string  $statement  The tampering, one statement.
     * @param  ?AuditChainVerifier  $verifier  The walk; the application's own unless given.
     */
    private function tampered(string $statement, ?AuditChainVerifier $verifier = null): ChainVerdict
    {
        $pdo = DB::connection()->getPdo();
        $pdo->beginTransaction();
        try {
            $pdo->exec('ALTER TABLE audit_entries DISABLE TRIGGER USER');
            $pdo->exec('ALTER TABLE audit_sensitive_values DROP CONSTRAINT audit_sensitive_values_audit_entry_id_foreign');
            $pdo->exec($statement);

            return ($verifier ?? $this->app->make(AuditChainVerifier::class))->verify();
        } finally {
            $pdo->rollBack();
        }
    }
}
