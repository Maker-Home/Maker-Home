<?php

declare(strict_types=1);

namespace Tests\Feature\Audit;

use App\Console\Commands\OneOff\ReencryptSecretsCommand;
use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\OperatorFacts;
use App\Contracts\RandomSource;
use App\Contracts\Settings\ReencryptableStore;
use App\Services\Audit\AuditChainWriter;
use App\Services\Audit\AuditPath;
use App\Services\Audit\AuditReader;
use App\Services\Audit\AuditSensitiveValueSecrets;
use App\Support\Audit\AuditFieldChange;
use App\Support\Audit\AuditFilter;
use App\Support\Audit\AuditPage;
use App\Support\Audit\PersonFieldRecords;
use App\Support\Audit\PersonRecordReferences;
use App\Support\Database\PostgresNamedLock;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\MasterKey;
use App\Support\Settings\ReencryptableStores;
use App\Support\Settings\StoredSecret;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Audit\AuditedThing;
use Tests\Support\Audit\AuditTestTables;
use Tests\Support\Audit\ConcurrentReencryption;
use Tests\Support\Audit\FixedAuditReadAllowance;
use Tests\Support\Audit\GateOpenedOnFirstLock;
use Tests\Support\Audit\NotedNamedLock;
use Tests\Support\Audit\Things;
use Tests\Support\FakeActorContext;
use Tests\Support\FixedOperatorFacts;
use Tests\Support\MemoryLogger;
use Tests\Support\Settings\RunningProcesses;
use Tests\Support\Settings\SystemAdminFor;
use Tests\TestCase;

/**
 * The audit trail's kept-apart values are encrypted again under a new master key (docs/design.md SEC-64,
 * AUD-6, AUD-9): each keeps its id, its entry, its record and its field, the entry and its fingerprint
 * are not touched, and the value reads the same under the new key alone; the store takes the lock on the
 * record's kept-apart values before it reads the value for update, so a removal of the record's values at
 * the same moment removes the value as it is put back. The one-off that encrypts every value again gives its
 * locks back after each batch, so no number of values can fill the database's table of locks; that case
 * makes a batch and a half of values and is in the group slow, which the default run leaves out and a
 * landing runs: `mh test phpunit integration --group slow`.
 */
final class AuditSensitiveValueSecretsTest extends TestCase
{
    private Keyring $replaced;

    private MasterKey $retired;

    private MasterKey $current;

    /** @var list<string> The things this test made, whose kept-apart values are removed at its end. */
    private array $made = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        AuditTestTables::ensure();
        $this->app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $retiredText = config('app.keyring.master_key');
        $this->assertIsString($retiredText);
        $this->retired = MasterKey::fromText($retiredText);
        $this->current = MasterKey::fromText(($this->retired->version + 1).':'.bin2hex(random_bytes(MasterKey::BYTES)));
        $this->replaced = new Keyring($this->current, [$this->retired], $this->app->make(RandomSource::class));
    }

    public function test_a_value_under_the_retired_key_is_encrypted_again_in_place_and_reads_the_same(): void
    {
        $thing = $this->thing(['name' => 'kept apart', 'contact_email' => 'kept-apart@example.org']);
        $before = DB::table('audit_sensitive_values')->where('record_public_id', $thing->public_id)->first();
        $this->assertNotNull($before);
        $entry = DB::table('audit_entries')->where('id', $before->audit_entry_id)->first();
        $this->assertNotNull($entry);
        $store = $this->store();

        $listed = array_values(array_filter(iterator_to_array($store->underOldKeys(), false), static fn (StoredSecret $secret): bool => $secret->id === $before->public_id));
        $again = DB::transaction(static fn (): bool => $store->reencrypt($listed[0]));
        $twice = DB::transaction(static fn (): bool => $store->reencrypt($listed[0]));

        $this->assertSame('{enc:'.$this->retired->version.'.1}', $listed[0]->keys);
        $this->assertTrue($again);
        $this->assertFalse($twice);
        $after = DB::table('audit_sensitive_values')->where('public_id', $before->public_id)->first();
        $this->assertNotNull($after);
        $this->assertStringStartsWith('{enc:'.($this->retired->version + 1).'.1}', (string) $after->encrypted_values);
        $this->assertSame([$before->audit_entry_id, $before->record_type, $before->record_public_id, $before->field], [$after->audit_entry_id, $after->record_type, $after->record_public_id, $after->field]);
        $alone = new Keyring($this->current, [], $this->app->make(RandomSource::class));
        $this->assertSame(['after' => 'kept-apart@example.org'], json_decode($alone->decrypt(AuditChainWriter::sensitiveValuePurpose(), (string) $after->encrypted_values), true));
        $this->assertEquals($entry, DB::table('audit_entries')->where('id', $before->audit_entry_id)->first());
        $this->assertNotContains($before->public_id, array_map(static fn (StoredSecret $secret): string => $secret->id, iterator_to_array($store->underOldKeys(), false)));

        $records = new PersonFieldRecords;
        $records->add(AuditedThing::class);
        $page = (new AuditReader($this->app->make(ConnectionResolverInterface::class), $alone, $records, new MemoryLogger, new PersonRecordReferences))
            ->read(AuditFilter::forRecord('auditedThing', $thing->public_id), new FixedAuditReadAllowance(true));
        $this->assertInstanceOf(AuditPage::class, $page);
        $email = array_values(array_filter($page->entries[0]->changes, static fn (AuditFieldChange $change): bool => $change->field === 'contactEmail'))[0];
        $this->assertSame('kept-apart@example.org', $email->after);
    }

    public function test_a_value_removed_meanwhile_is_not_brought_back(): void
    {
        $thing = $this->thing(['name' => 'forgotten', 'contact_email' => 'forgotten@example.org']);
        $id = (string) DB::table('audit_sensitive_values')->where('record_public_id', $thing->public_id)->value('public_id');
        $listed = new StoredSecret($id, '{enc:'.$this->retired->version.'.1}');
        DB::transaction(fn (): int => $this->app->make(AuditPath::class)->removeSensitiveValues('auditedThing', $thing->public_id));
        $store = $this->store();

        $this->assertFalse(DB::transaction(static fn (): bool => $store->reencrypt($listed)));
        $this->assertSame(0, DB::table('audit_sensitive_values')->where('public_id', $id)->count());
    }

    public function test_a_removal_while_the_value_is_encrypted_again_removes_the_value_put_back(): void
    {
        $thing = $this->thing(['name' => 'removed meanwhile', 'contact_email' => 'removed-meanwhile@example.org']);
        $valueId = (string) DB::table('audit_sensitive_values')->where('record_public_id', $thing->public_id)->value('public_id');
        $locks = $this->app->make(PostgresNamedLock::class);
        $gate = 'test.gate.'.bin2hex(random_bytes(8));
        $this->assertTrue($locks->takeForSession($gate, 0));
        // The store itself, in a process of its own, holds the value taken out and put back, and commits once the gate opens.
        $process = proc_open(
            [PHP_BINARY, '-r', ConcurrentReencryption::command($this->current->version.':'.bin2hex(random_bytes(MasterKey::BYTES)), $valueId, $gate)],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__, 3),
        );
        $this->assertIsResource($process);
        $said = fgets($pipes[1]);
        $this->app->instance(NamedLock::class, new GateOpenedOnFirstLock($locks, $gate));
        $this->app->forgetInstance(AuditPath::class);

        $removed = $said === "done\n" ? DB::transaction(fn (): int => $this->app->make(AuditPath::class)->removeSensitiveValues('auditedThing', $thing->public_id)) : 0;

        $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame("done\n", $said, (string) $output);
        $this->assertSame(0, proc_close($process), "The other process failed: {$output}");
        $this->assertSame('', $output);
        $this->assertSame(1, $removed);
        $this->assertSame(0, DB::table('audit_sensitive_values')->where('record_public_id', $thing->public_id)->count(), 'The value put back is removed too.');
    }

    public function test_the_value_is_read_for_update_only_under_the_lock_on_its_records_kept_apart_values(): void
    {
        $thing = $this->thing(['name' => 'locked first', 'contact_email' => 'locked-first@example.org']);
        $valueId = (string) DB::table('audit_sensitive_values')->where('record_public_id', $thing->public_id)->value('public_id');
        $seen = [];
        $note = static function (string $what) use (&$seen): void {
            $seen[] = $what;
        };
        DB::listen(static function (QueryExecuted $query) use ($note): void {
            $note('query '.$query->sql);
        });
        $store = new AuditSensitiveValueSecrets($this->app->make(ConnectionResolverInterface::class), $this->replaced, new NotedNamedLock($this->app->make(NamedLock::class), $note));

        $again = DB::transaction(static fn (): bool => $store->reencrypt(new StoredSecret($valueId, '')));

        $this->assertTrue($again);
        $lock = array_search('lock '.AuditPath::keptApartValuesLock('auditedThing', $thing->public_id), $seen, true);
        $forUpdate = array_keys(array_filter($seen, static fn (string $what): bool => str_starts_with($what, 'query ') && str_contains($what, 'audit_sensitive_values') && str_contains($what, 'for update')));
        $this->assertIsInt($lock, 'The lock on the record\'s kept-apart values is taken.');
        $this->assertNotSame([], $forUpdate, 'The value is read for update.');
        $this->assertLessThan($forUpdate[0], $lock, 'The lock is taken before the value is read for update.');
    }

    #[Group('slow')]
    public function test_the_one_off_gives_its_locks_back_after_each_batch_so_they_never_fill_the_databases_table(): void
    {
        // One batch and half of another: enough to see the locks given back where the second batch begins.
        $count = ReencryptSecretsCommand::BATCH + intdiv(ReencryptSecretsCommand::BATCH, 2);
        $ids = [];
        /** @var \ArrayObject<int, int> $locks How many locks the one-off's connection held as each value was reached. */
        $locks = new \ArrayObject;
        for ($made = 0; $made < $count; $made += 100) {
            DB::transaction(function () use ($made, $count): void {
                for ($index = $made; $index < min($made + 100, $count); $index++) {
                    $thing = Things::create(['name' => 'many '.$index, 'contact_email' => "many-{$index}@example.org"]);
                    $this->made[] = $thing->public_id;
                }
            });
        }
        foreach (DB::table('audit_sensitive_values')->whereIn('record_public_id', $this->made)->pluck('public_id') as $id) {
            $ids[(string) $id] = true;
        }
        $this->app->instance(Keyring::class, $this->replaced);
        $store = new AuditSensitiveValueSecrets($this->app->make(ConnectionResolverInterface::class), $this->replaced, $this->app->make(NamedLock::class));
        $stores = new ReencryptableStores;
        $stores->add('auditSensitiveValues', static fn (): ReencryptableStore => new readonly class($store, $ids, $locks) implements ReencryptableStore
        {
            /**
             * @param  AuditSensitiveValueSecrets  $store  The store.
             * @param  array<string, true>  $ids  The values this test made.
             * @param  \ArrayObject<int, int>  $locks  How many locks the one-off's connection held as each value was reached.
             */
            public function __construct(private AuditSensitiveValueSecrets $store, private array $ids, private \ArrayObject $locks) {}

            /**
             * The store's name.
             */
            #[\Override]
            public function name(): string
            {
                return $this->store->name();
            }

            /**
             * The values this test made, those under an old key.
             *
             * @return \Generator<int, StoredSecret>
             */
            #[\Override]
            public function underOldKeys(): \Generator
            {
                foreach ($this->store->underOldKeys() as $secret) {
                    if (isset($this->ids[$secret->id])) {
                        yield $secret;
                    }
                }
            }

            /**
             * As the store.
             *
             * @return list<string>
             */
            #[\Override]
            public function reaches(): array
            {
                return $this->store->reaches();
            }

            /**
             * As the store.
             */
            #[\Override]
            public function canReencrypt(): bool
            {
                return true;
            }

            /**
             * As the store, noting first how many locks the connection holds.
             *
             * @param  StoredSecret  $secret  The value.
             */
            #[\Override]
            public function reencrypt(StoredSecret $secret): bool
            {
                $held = DB::selectOne('SELECT count(*) AS held FROM pg_locks WHERE pid = pg_backend_pid()');
                $this->locks->append($held === null ? 0 : (int) $held->held);

                return $this->store->reencrypt($secret);
            }
        });
        $this->app->instance(ReencryptableStores::class, $stores);
        $this->app->instance(OperatorFacts::class, new FixedOperatorFacts('server-host', 'operator'));
        /** @var ConsoleKernel $console The application's own kernel, which the contract names. */
        $console = $this->app->make(Kernel::class);
        $console->setArtisan(null);
        $admin = SystemAdminFor::make($this->app);
        RunningProcesses::onKeyOf($this->app, $this->replaced);

        [$exit, $output] = $this->runCommand('mh:oneoff:reencrypt-secrets', ['masterVersion' => (string) $this->current->version, '--dry-run' => 'no', '--for' => $admin->public_id]);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Encrypted again: '.count($ids).'.', $output);
        /** @var non-empty-list<int> $noted */
        $noted = array_values($locks->getArrayCopy());
        $this->assertCount(count($ids), $noted, 'The locks held are noted at each value.');
        $this->assertGreaterThan($noted[0] + 5, $noted[ReencryptSecretsCommand::BATCH - 1], 'Within a batch the locks grow with the values, which is why a batch has an end.');
        $this->assertLessThanOrEqual($noted[0] + 5, $noted[ReencryptSecretsCommand::BATCH], 'Where the second batch begins the locks of the first are given back.');
        $this->assertLessThanOrEqual($noted[ReencryptSecretsCommand::BATCH - 1] + 5, max($noted), 'No later value holds more than the end of a batch did, so the locks never grow with the number of values.');
        $this->assertSame(0, DB::table('audit_sensitive_values')->whereIn('record_public_id', $this->made)->where('encrypted_values', 'not like', '{enc:'.$this->current->version.'.%')->count());
    }

    public function test_it_is_refused_outside_a_transaction(): void
    {
        $this->expectException(\LogicException::class);

        $this->store()->reencrypt(new StoredSecret('none', '{enc:1.1}'));
    }

    /**
     * Remove the kept-apart values of what the test made, which it left under a key no other test holds,
     * so another test that reads every kept-apart value is not handed one it cannot decrypt.
     */
    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->made as $publicId) {
            DB::transaction(fn (): int => $this->app->make(AuditPath::class)->removeSensitiveValues('auditedThing', $publicId));
        }
        parent::tearDown();
    }

    /**
     * Save a new thing, and remember to remove its kept-apart values at the end.
     *
     * @param  array<string, mixed>  $attributes  Its columns.
     */
    private function thing(array $attributes): AuditedThing
    {
        $thing = DB::transaction(static fn (): AuditedThing => Things::create($attributes));
        $this->made[] = $thing->public_id;

        return $thing;
    }

    /**
     * The store on the keyring after the replacement.
     */
    private function store(): AuditSensitiveValueSecrets
    {
        return new AuditSensitiveValueSecrets($this->app->make(ConnectionResolverInterface::class), $this->replaced, $this->app->make(NamedLock::class));
    }
}
