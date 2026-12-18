<?php

declare(strict_types=1);

namespace Tests\Feature\Audit;

use App\Contracts\ActorContext;
use App\Support\Audit\ChangedRecord;
use App\Support\Audit\ChangedRecordsListeners;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\Audit\AuditedThing;
use Tests\Support\Audit\AuditTestTables;
use Tests\Support\Audit\RecordingChangedRecords;
use Tests\Support\Audit\Things;
use Tests\Support\FakeActorContext;
use Tests\Support\MemoryLogger;
use Tests\TestCase;

/**
 * The audit path's one listener point (docs/design.md AUD-1): just before a transaction commits it hands the types
 * and the ids of the records it changed, each once and never a value, to every registered listener, a
 * record written with no entry, as a touch is, among them; it hands nothing for a change rolled back, a
 * savepoint rolled back or a transaction that changed nothing; what a listener writes commits with the change; and a listener that throws is logged as an error, what
 * it wrote is rolled back, the next listener still hears, and the change commits.
 */
final class ChangedRecordsDispatcherTest extends TestCase
{
    private RecordingChangedRecords $first;

    private RecordingChangedRecords $second;

    private MemoryLogger $log;

    /** Whether a change of a test fails after its write. */
    private bool $changesFail = true;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        AuditTestTables::ensure();
        $this->swap(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $this->log = new MemoryLogger;
        $this->swap(LoggerInterface::class, $this->log);
        $this->first = new RecordingChangedRecords;
        $this->second = new RecordingChangedRecords;
        $listeners = $this->app->make(ChangedRecordsListeners::class);
        $listeners->add(fn (): RecordingChangedRecords => $this->first);
        $listeners->add(fn (): RecordingChangedRecords => $this->second);
    }

    public function test_a_commit_hands_on_the_type_and_the_id_of_each_record_changed_once_and_never_a_value(): void
    {
        $name = 'kept-name-'.bin2hex(random_bytes(6));
        $before = DB::transaction(static fn (): AuditedThing => Things::create(['name' => 'before']));
        $this->first->forget();
        $this->second->forget();

        [$made, $removed] = DB::transaction(static function () use ($name, $before): array {
            $made = Things::create(['name' => $name, 'contact_email' => $name.'@example.org']);
            $made->name = $name.'-again';
            $made->save();
            $before->delete();

            return [$made, $before];
        });

        $this->assertSame($name.'-again', Things::find((int) $made->getKey())->name, 'The value was saved, where a listener could have been told it.');
        $this->assertCount(1, $this->first->told, 'One commit tells once.');
        $this->assertEquals([new ChangedRecord('auditedThing', (string) $made->public_id), new ChangedRecord('auditedThing', (string) $removed->public_id)], $this->first->told[0], 'Each record changed is handed on once, made and removed alike, in the order first changed.');
        $this->assertEquals($this->first->told, $this->second->told, 'Every listener is told.');
        $told = serialize($this->first->told);
        $this->assertStringContainsString((string) $made->public_id, $told);
        $this->assertStringNotContainsString($name, $told, 'No value of a record is handed on.');
    }

    public function test_a_touch_that_writes_no_entry_still_hands_the_record_on(): void
    {
        $thing = DB::transaction(static fn (): AuditedThing => Things::create(['name' => 'touched']));
        $this->first->forget();
        $this->travel(5)->seconds();

        DB::transaction(static fn (): bool => $thing->touch());

        $this->assertSame(1, DB::table('audit_entries')->where('record_public_id', $thing->public_id)->count(), 'The touch wrote no entry.');
        $this->assertEquals([[new ChangedRecord('auditedThing', (string) $thing->public_id)]], $this->first->told);
    }

    public function test_a_change_rolled_back_hands_on_nothing(): void
    {
        $name = 'rolled-'.bin2hex(random_bytes(6));

        $failed = null;
        try {
            DB::transaction(function () use ($name): void {
                Things::create(['name' => $name]);
                if ($this->changesFail) {
                    throw new \RuntimeException('The change fails.');
                }
            });
        } catch (\RuntimeException $failure) {
            $failed = $failure;
        }

        $this->assertInstanceOf(\RuntimeException::class, $failed);
        $this->assertSame('The change fails.', $failed->getMessage());
        $this->assertSame(0, DB::table('audit_test_things')->where('name', $name)->count());
        $this->assertSame([], $this->first->told, 'A change rolled back hands on nothing.');
    }

    public function test_a_savepoint_rolled_back_hands_on_nothing_of_it_and_a_transaction_that_changed_nothing_tells_nobody(): void
    {
        $kept = DB::transaction(static function (): AuditedThing {
            $kept = Things::create(['name' => 'kept']);
            try {
                DB::transaction(static function (): void {
                    Things::create(['name' => 'dropped']);

                    throw new \RuntimeException('The inner change fails.');
                });
            } catch (\RuntimeException) {
                // The savepoint is rolled back, and the outer change goes on.
            }

            return $kept;
        });
        DB::transaction(static fn (): int => DB::table('audit_test_things')->count());

        $this->assertCount(1, $this->first->told, 'A transaction that changed nothing tells nobody.');
        $this->assertEquals([new ChangedRecord('auditedThing', (string) $kept->public_id)], $this->first->told[0], 'Nothing of a savepoint rolled back is handed on.');
    }

    public function test_what_a_listener_writes_commits_with_the_change(): void
    {
        $saved = 'saved-by-listener-'.bin2hex(random_bytes(6));
        $this->first->saves = $saved;

        DB::transaction(static fn (): AuditedThing => Things::create(['name' => 'changed']));

        $this->assertSame(1, DB::table('audit_test_things')->where('name', $saved)->count(), 'What a listener writes commits with the change.');
        $this->assertCount(1, $this->first->told, 'A record a listener saves is not told again.');
    }

    public function test_a_listener_that_throws_is_logged_its_writes_are_rolled_back_and_the_change_commits(): void
    {
        $name = 'survives-'.bin2hex(random_bytes(6));
        $dropped = 'dropped-by-listener-'.bin2hex(random_bytes(6));
        $this->first->saves = $dropped;
        $this->first->throws = true;

        $thing = DB::transaction(static fn (): AuditedThing => Things::create(['name' => $name]));

        $this->assertSame(1, DB::table('audit_test_things')->where('name', $name)->count(), 'The change commits.');
        $this->assertSame(1, DB::table('audit_entries')->where('record_public_id', (string) $thing->public_id)->count(), 'And so does its audit entry.');
        $this->assertSame(0, DB::table('audit_test_things')->where('name', $dropped)->count(), 'What the failed listener wrote is rolled back.');
        $this->assertTrue($this->log->has('error', 'A listener to changed records failed, and the change commits without what it did'));
        $this->assertCount(1, $this->second->told, 'The next listener still hears.');
    }
}
