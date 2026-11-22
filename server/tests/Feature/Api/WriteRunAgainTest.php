<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Contracts\ActorContext;
use App\Contracts\CallerIdentifier;
use App\Contracts\PermissionAnswer;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Contracts\ReauthenticationVerifier;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\WorkingTable;
use App\Http\Middleware\RequireIfMatch;
use App\Services\Audit\AuditChainVerifier;
use App\Services\Audit\MigrationWindow;
use App\Support\Api\Caller;
use App\Support\Database\TransactionTry;
use App\Support\PublicIdGenerator;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Api\EveryRecordPermissionAnswer;
use Tests\Support\Api\Operations\RunAgainScript;
use Tests\Support\Api\RecordingRefusedPermissions;
use Tests\Support\Api\RunAgainOperations;
use Tests\Support\Api\ScriptedCallerIdentifier;
use Tests\Support\Api\ScriptedReauthentications;
use Tests\Support\Audit\AuditedThing;
use Tests\Support\Audit\AuditTestTables;
use Tests\Support\Audit\Things;
use Tests\Support\FakeActorContext;
use Tests\Support\MemoryLogger;

/**
 * A write the database stopped because another was changing the same records at the same moment is run again
 * whole by the transaction step (docs/design.md API-28), through the whole kernel on an operation that exists
 * only in the tests and renames a thing of the audit tests: a deadlock or a serialization failure, thrown out of
 * the operation or inside a nested transaction, runs the try again up to three tries, and each try run again
 * starts as the first did, each model the path holds as it was resolved, and is one warning in the log. A try that
 * called a plugin or wrote what a rollback keeps is never run again; neither is a wait for a lock that ran out. What
 * is not got done is answered `unavailable` with the seconds to wait, and a call is never answered by what an
 * earlier call in the same process left.
 */
final class WriteRunAgainTest extends ApiTestCase
{
    private const string WARNING = 'A write was run again after the database stopped it';

    /**
     * The name of the trigger, its function and its sequence that one test puts on the idempotency table: its own,
     * so that a run removes what a broken run left before it makes them.
     */
    private const string KEEP_TRIGGER = 'write_run_again_keep_test';

    /** Whether this test made the trigger on the idempotency table, which its tear-down removes. */
    private bool $keepTriggerMade = false;

    private RunAgainScript $script;

    private MemoryLogger $log;

    /** Keeps each refusal counted against a caller. */
    private RecordingRefusedPermissions $refused;

    private ScriptedReauthentications $reauthentications;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        AuditTestTables::ensure();
        $callers = new ScriptedCallerIdentifier;
        $ids = $this->app->make(PublicIdGenerator::class);
        $callers->accept('memberToken', new Caller(CredentialType::Token, $ids->next(), $ids->next(), [TokenScope::Everything]));
        $this->app->instance(CallerIdentifier::class, $callers);
        $this->app->instance(PermissionAnswer::class, new EveryRecordPermissionAnswer(true));
        $this->reauthentications = new ScriptedReauthentications;
        $this->app->instance(ReauthenticationVerifier::class, $this->reauthentications);
        $this->refused = new RecordingRefusedPermissions;
        $this->app->instance(RefusedPermissions::class, $this->refused);
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
        $this->script = RunAgainOperations::register($this->app);
    }

    #[\Override]
    protected function tearDown(): void
    {
        try {
            if ($this->keepTriggerMade) {
                $this->dropKeepTrigger();
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_a_deadlock_runs_the_write_again_and_it_is_kept_once_with_one_audit_entry_one_hook_and_one_warning(): void
    {
        $thing = $this->thing();
        $this->script->failures = [1 => '40P01'];
        $this->script->nested = true;
        $key = 'run-again-'.bin2hex(random_bytes(6));

        $answer = $this->rename($thing, 'renamed-once', $key);

        $answer->assertStatus(200)->assertJsonPath('name', 'renamed-once')->assertJsonPath('run', 2);
        $this->assertSame(2, $this->script->runs);
        $this->assertSame('renamed-once', Things::find((int) $thing->getKey())->getAttribute('name'));
        $this->assertSame(1, DB::table('audit_entries')->where('record_public_id', $thing->getAttribute('public_id'))->where('action', 'updated')->count(), 'One audit entry.');
        $verdict = $this->app->make(AuditChainVerifier::class)->verify();
        $this->assertTrue($verdict->isWhole(), (string) $verdict->reason);
        $this->assertSame(1, DB::table(WorkingTable::HookOutbox->value)->where('ids', 'like', '%'.$thing->getAttribute('public_id').'%')->count(), 'One hook.');
        $this->assertSame(1, DB::table(WorkingTable::IdempotencyKeys->value)->where('key', $key)->count(), 'One kept answer.');
        $warnings = array_values(array_filter($this->log->entries(), static fn (array $entry): bool => $entry['message'] === self::WARNING));
        $this->assertCount(1, $warnings);
        $this->assertSame('warning', $warnings[0]['level']);
        $this->assertSame(['operationId' => 'renameThing', 'try' => 2, 'sqlState' => '40P01'], $warnings[0]['context']);
        $this->assertSame([], $this->log->messages('error'), 'The failure run again is not reported.');

        $repeat = $this->rename($thing, 'renamed-once', $key);

        $repeat->assertStatus(200);
        $this->assertSame($answer->getContent(), $repeat->getContent(), 'A repeat is answered with the kept answer.');
        $this->assertSame(2, $this->script->runs, 'A repeat runs nothing.');
    }

    public function test_three_failures_in_a_row_are_answered_unavailable_after_three_tries_and_a_serialization_failure_runs_again_like_a_deadlock(): void
    {
        $thing = $this->thing();
        $this->script->failures = [1 => '40001', 2 => '40P01', 3 => '40P01'];

        $answer = $this->rename($thing, 'never-renamed');

        $this->assertBusy($answer);
        $this->assertSame(3, $this->script->runs);
        $this->assertSame('thing', substr((string) Things::find((int) $thing->getKey())->getAttribute('name'), 0, 5), 'Nothing is written.');
        $warnings = array_values(array_filter($this->log->entries(), static fn (array $entry): bool => $entry['message'] === self::WARNING));
        $this->assertSame([[2, '40001'], [3, '40P01']], array_map(static fn (array $entry): array => [$entry['context']['try'], $entry['context']['sqlState']], $warnings));
        $this->assertCount(1, $this->log->messages('error'), 'The failure that ends the call is reported once.');
    }

    public function test_a_deadlock_after_a_plugin_call_is_not_run_again(): void
    {
        $thing = $this->thing();
        $this->script->failures = [1 => '40P01'];
        $this->script->pluginAction = 'sample.call';

        $this->assertBusy($this->rename($thing, 'after-a-plugin'));
        $this->assertSame(1, $this->script->runs);
    }

    public function test_a_deadlock_after_a_write_a_rollback_keeps_is_not_run_again(): void
    {
        $thing = $this->thing();
        $this->script->failures = [1 => '40P01'];
        $this->script->writeKept = true;

        $this->assertBusy($this->rename($thing, 'after-a-kept-write'));
        $this->assertSame(1, $this->script->runs);
        $this->assertSame(2, $this->script->keptWrites, 'Written in the try, and again after its rollback, once.');
    }

    public function test_making_a_plugin_alone_does_not_stop_a_try_from_being_run_again(): void
    {
        $thing = $this->thing();
        $this->script->failures = [1 => '40P01'];
        $this->script->pluginAction = 'sample.make';

        $this->rename($thing, 'after-a-make')->assertStatus(200);
        $this->assertSame(2, $this->script->runs);
    }

    public function test_a_wait_for_a_lock_that_runs_out_is_tried_once_and_answered_unavailable(): void
    {
        $thing = $this->thing();
        $this->script->holdsRowFor = 100;
        $holder = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        try {
            $holder->beginTransaction();
            $holder->prepare('SELECT id FROM audit_test_things WHERE id = ? FOR UPDATE')->execute([$thing->getKey()]);

            $answer = $this->rename($thing, 'held-elsewhere');
        } finally {
            $holder->rollBack();
            $holder = null;
        }

        $this->assertBusy($answer);
        $this->assertSame(1, $this->script->runs);
        $this->assertSame([], array_values(array_filter($this->log->entries(), static fn (array $entry): bool => $entry['message'] === self::WARNING)));
    }

    public function test_a_try_run_again_starts_as_the_first_did(): void
    {
        $thing = $this->thing();
        $resolvedAs = (string) $thing->getAttribute('name');
        $this->script->failures = [1 => '40P01'];
        $this->script->count = true;
        $this->script->marksFirst = true;
        $key = 'run-again-'.bin2hex(random_bytes(6));

        $this->rename($thing, 'renamed-clean', $key)->assertStatus(200);

        $this->assertSame(1, $this->script->counted, 'A count asked in each try is written once.');
        $this->assertSame(['withheld' => false, 'failed' => false, 'people' => 0, 'name' => $resolvedAs, 'kept' => [2]], $this->script->seen[1], 'The marks, the path record and what was kept of the caller are as they were before the first try.');
        $this->assertSame(['withheld' => false, 'failed' => false, 'people' => 0, 'name' => $resolvedAs, 'kept' => [1]], $this->script->seen[0]);
        $this->assertSame('{}', DB::table(WorkingTable::IdempotencyKeys->value)->where('key', $key)->value('answered_people'), 'The answer is kept with the second try\'s people.');
    }

    public function test_an_answer_withheld_in_a_try_run_again_is_not_counted_for_the_try_that_ends_the_call(): void
    {
        $thing = $this->thing();
        $this->script->failures = [1 => '40P01'];
        $this->script->marksFirst = true;
        $this->script->refuses = true;

        $this->rename($thing, 'refused-later')->assertJsonPath('error.code', 'inChargeElsewhere');

        $this->assertSame(2, $this->script->runs);
        $this->assertSame([], $this->refused->counted);
    }

    public function test_a_write_that_committed_is_never_run_again_when_work_after_its_commit_fails(): void
    {
        foreach ([true, false] as $keyed) {
            $thing = $this->thing();
            $this->script->runs = 0;
            $this->script->afterCommitFails = true;
            $key = 'run-again-'.bin2hex(random_bytes(6));

            $answer = $this->rename($thing, 'committed-once', $keyed ? $key : '');

            $answer->assertStatus(500)->assertJsonPath('error.code', 'unexpected');
            $this->assertNull($answer->headers->get('Retry-After'), 'A write that stands is never answered as one to send again.');
            $this->assertSame(1, $this->script->runs, 'Run once, with a key or without.');
            $this->assertSame('committed-once', Things::find((int) $thing->getKey())->getAttribute('name'), 'The write stands.');
            $this->assertSame(1, DB::table('audit_entries')->where('record_public_id', $thing->getAttribute('public_id'))->where('action', 'updated')->count());
            $this->assertSame([], array_values(array_filter($this->log->entries(), static fn (array $entry): bool => $entry['message'] === self::WARNING)));
            $this->assertContains('A database statement failed', $this->log->messages('error'), 'Reported as before.');
            if ($keyed) {
                $this->script->afterCommitFails = false;
                $this->rename($thing, 'committed-once', $key)->assertStatus(200)->assertJsonPath('run', 1);
                $this->assertSame(1, $this->script->runs, 'A resend with the key is answered with the kept answer.');
            }
        }
    }

    public function test_a_commit_the_database_refused_is_run_again_and_one_after_which_a_count_was_written_is_not(): void
    {
        $failures = new \ArrayObject(['left' => 0]);
        $tries = $this->app->make(TransactionTry::class);
        // Only the commit of the step's own transaction is refused, not one a step before it makes.
        Event::listen(TransactionCommitting::class, static function () use ($failures, $tries): void {
            if ($tries->number() > 0 && $failures['left'] > 0) {
                $failures['left']--;
                $failure = new \PDOException('SQLSTATE[40001]: the test\'s failure on purpose');
                $failure->errorInfo = ['40001', 7, 'the test\'s failure on purpose'];

                throw $failure;
            }
        });
        $thing = $this->thing();
        $failures['left'] = 1;

        $this->rename($thing, 'committed-on-the-second')->assertStatus(200);

        $this->assertSame(2, $this->script->runs);
        $this->assertSame('committed-on-the-second', Things::find((int) $thing->getKey())->getAttribute('name'));

        $this->script->runs = 0;
        $this->script->count = true;
        $failures['left'] = 1;

        $this->assertBusy($this->rename($thing, 'counted-once'));

        $this->assertSame(1, $this->script->runs, 'A count written at the rollback inside the commit ends the call.');
        $this->assertSame(1, $this->script->counted, 'The count is written once.');
        $this->assertSame('committed-on-the-second', Things::find((int) $thing->getKey())->getAttribute('name'));
    }

    public function test_a_deadlock_keeping_the_idempotency_answer_runs_the_write_again(): void
    {
        $thing = $this->thing();
        $key = 'run-again-'.bin2hex(random_bytes(6));
        $name = self::KEEP_TRIGGER;
        $table = WorkingTable::IdempotencyKeys->value;
        $this->dropKeepTrigger();
        $this->keepTriggerMade = true;
        $this->app->make(MigrationWindow::class)->during(static function () use ($name, $key, $table): void {
            DB::statement("CREATE SEQUENCE {$name}");
            DB::statement("CREATE FUNCTION {$name}() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN IF NEW.key = '{$key}' AND nextval('{$name}') = 1 THEN RAISE EXCEPTION 'deadlock detected' USING ERRCODE = '40P01'; END IF; RETURN NEW; END \$\$");
            DB::statement("CREATE TRIGGER {$name} BEFORE INSERT ON {$table} FOR EACH ROW EXECUTE FUNCTION {$name}()");
        });

        $answer = $this->rename($thing, 'kept-on-the-second', $key);

        $answer->assertStatus(200)->assertJsonPath('run', 2);
        $this->assertSame(1, DB::table($table)->where('key', $key)->count());
        $this->assertSame(1, DB::table('audit_entries')->where('record_public_id', $thing->getAttribute('public_id'))->where('action', 'updated')->count());
    }

    public function test_a_deadlock_at_the_reauthentication_claim_runs_the_write_again(): void
    {
        $thing = $this->thing();
        $failure = new \PDOException('SQLSTATE[40P01]: the test\'s failure on purpose');
        $failure->errorInfo = ['40P01', 7, 'the test\'s failure on purpose'];
        $this->reauthentications->claimThrows = $failure;

        $this->rename($thing, 'after-the-claim')->assertStatus(200)->assertJsonPath('run', 1);

        $this->assertSame(1, $this->script->runs, 'The operation runs once, in the second try.');
        $this->assertCount(1, array_filter($this->log->entries(), static fn (array $entry): bool => $entry['message'] === self::WARNING));
    }

    public function test_a_deadlock_at_the_lock_of_the_if_match_check_runs_the_write_again(): void
    {
        $thing = $this->thing();
        $this->script->lockFailures = 1;

        $this->rename($thing, 'after-the-lock', null, RunAgainOperations::HELD_PATH)->assertStatus(200)->assertJsonPath('run', 1);

        $this->assertSame(0, $this->script->lockFailures, 'The lock was asked, and failed once.');
        $this->assertSame(1, $this->script->runs, 'The operation runs once, in the second try.');
        $this->assertCount(1, array_filter($this->log->entries(), static fn (array $entry): bool => $entry['message'] === self::WARNING));
    }

    public function test_a_try_run_again_finds_each_model_the_path_holds_as_it_was_resolved(): void
    {
        foreach ([RunAgainOperations::PATH => [], RunAgainOperations::HELD_PATH => ['twin']] as $path => $relations) {
            $thing = $this->thing();
            $resolvedAs = (string) $thing->getAttribute('name');
            $this->script->runs = 0;
            $this->script->seen = [];
            $this->script->found = [];
            $this->script->failures = [1 => '40P01'];
            $this->script->changesInPlace = true;

            $this->rename($thing, 'renamed-after-a-change', null, $path)->assertStatus(200)->assertJsonPath('run', 2);

            $asResolved = ['original' => $resolvedAs, 'relations' => $relations, 'twin' => $relations === [] ? null : $resolvedAs, 'wasRecentlyCreated' => false];
            $this->assertSame([$asResolved, $asResolved], $this->script->found, "The original attributes, the relations, a relation's own attributes and whether it was just made, put back for {$path}.");
            $this->assertSame([$resolvedAs, $resolvedAs], array_column($this->script->seen, 'name'), "The attributes put back for {$path}.");
            $this->assertSame('renamed-after-a-change', Things::find((int) $thing->getKey())->getAttribute('name'));
        }
    }

    public function test_a_call_after_one_that_failed_after_its_commit_is_answered_as_it_would_be_alone(): void
    {
        $thing = $this->thing();
        $this->script->afterCommitFails = true;
        $this->rename($thing, 'committed-once', '')->assertStatus(500)->assertJsonPath('error.code', 'unexpected');
        $this->script->afterCommitFails = false;
        $left = new \ArrayObject(['failures' => 1]);
        // The next call's path is resolved before the transaction step, and fails there.
        DB::connection()->beforeExecuting(static function (string $query) use ($left): void {
            if ($left['failures'] > 0 && str_contains($query, 'audit_test_things')) {
                $left['failures']--;
                $failure = new \PDOException('SQLSTATE[40P01]: the test\'s failure on purpose');
                $failure->errorInfo = ['40P01', 7, 'the test\'s failure on purpose'];

                throw $failure;
            }
        });

        $this->assertBusy($this->rename($thing, 'never-renamed'));

        $this->assertSame(0, $left['failures'], 'The second call failed before the step.');
        $this->assertSame(1, $this->script->runs, 'The second call ran nothing.');
    }

    public function test_a_path_record_deleted_in_a_try_run_again_is_deleted_by_the_second_try(): void
    {
        $thing = $this->thing();
        $this->script->deletes = true;
        $this->script->failures = [1 => '40P01'];

        $this->rename($thing, 'deleted')->assertStatus(200);

        $this->assertSame(2, $this->script->runs);
        $this->assertFalse((new AuditedThing)->newQuery()->whereKey($thing->getKey())->exists(), 'The row is deleted.');
        $this->assertSame(1, DB::table('audit_entries')->where('record_public_id', $thing->getAttribute('public_id'))->where('action', 'deleted')->count());
    }

    /**
     * A thing of the audit tests, made as a service would make it, with a name that sorts nowhere special.
     */
    private function thing(): AuditedThing
    {
        $actors = $this->app->make(ActorContext::class);

        return $actors->actingAs(FakeActorContext::person(), static fn (): AuditedThing => DB::transaction(static fn (): AuditedThing => Things::create(['name' => 'thing-'.bin2hex(random_bytes(4))])));
    }

    /**
     * Remove the trigger on the idempotency table, its function and its sequence, wherever they are left.
     */
    private function dropKeepTrigger(): void
    {
        $name = self::KEEP_TRIGGER;
        $table = WorkingTable::IdempotencyKeys->value;
        $this->app->make(MigrationWindow::class)->during(static function () use ($name, $table): void {
            DB::statement("DROP TRIGGER IF EXISTS {$name} ON {$table}");
            DB::statement("DROP FUNCTION IF EXISTS {$name}()");
            DB::statement("DROP SEQUENCE IF EXISTS {$name}");
        });
    }

    /**
     * Send the rename as a client would; to the rename of a held thing with an `If-Match`, which its answer never
     * compares.
     *
     * @param  AuditedThing  $thing  The thing.
     * @param  string  $name  The new name.
     * @param  ?string  $key  The idempotency key; a new one when null, and none when empty.
     * @param  string  $path  The operation's path, before the thing's id.
     * @return TestResponse<Response>
     */
    private function rename(AuditedThing $thing, string $name, ?string $key = null, string $path = RunAgainOperations::PATH): TestResponse
    {
        $key ??= 'run-again-'.bin2hex(random_bytes(6));

        return $this->callOperation('POST', $path.$thing->getAttribute('public_id'), ['name' => $name], [
            'Authorization' => 'Bearer memberToken',
            ...($key === '' ? [] : ['Idempotency-Key' => $key]),
            ...($path === RunAgainOperations::HELD_PATH ? [RequireIfMatch::HEADER => '*'] : []),
        ]);
    }

    /**
     * The answer to a write the database stopped that was not got done.
     *
     * @param  TestResponse<Response>  $answer  The answer.
     */
    private function assertBusy(TestResponse $answer): void
    {
        $answer->assertStatus(503)->assertJsonPath('error.code', 'unavailable')
            ->assertJsonPath('error.message', 'That could not be done just now. Please try again in a moment.');
        $this->assertSame('1', $answer->headers->get('Retry-After'));
    }
}
