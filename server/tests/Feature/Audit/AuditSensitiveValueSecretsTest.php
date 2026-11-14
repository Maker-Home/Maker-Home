<?php

declare(strict_types=1);

namespace Tests\Feature\Audit;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\RandomSource;
use App\Services\Audit\AuditChainWriter;
use App\Services\Audit\AuditPath;
use App\Services\Audit\AuditReader;
use App\Services\Audit\AuditSensitiveValueSecrets;
use App\Support\Audit\AuditFieldChange;
use App\Support\Audit\AuditFilter;
use App\Support\Audit\AuditPage;
use App\Support\Audit\PersonFieldRecords;
use App\Support\Database\PostgresNamedLock;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\MasterKey;
use App\Support\Settings\StoredSecret;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use PgSql\Connection;
use Tests\Support\Audit\AuditedThing;
use Tests\Support\Audit\AuditTestTables;
use Tests\Support\Audit\FixedAuditReadAllowance;
use Tests\Support\Audit\GateOpenedOnFirstLock;
use Tests\Support\Audit\Things;
use Tests\Support\FakeActorContext;
use Tests\TestCase;

/**
 * The audit trail's kept-apart values are encrypted again under a new master key (docs/design.md SEC-64,
 * AUD-6, AUD-9): each keeps its id, its entry, its record and its field, the entry and its fingerprint
 * are not touched, and the value reads the same under the new key alone; a removal of the record's values
 * at the same moment removes the value as it is put back.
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

        $listed = array_values(array_filter($store->underOldKeys(), static fn (StoredSecret $secret): bool => $secret->id === $before->public_id));
        $again = DB::transaction(static fn (): bool => $store->reencrypt($listed[0]));
        $twice = DB::transaction(static fn (): bool => $store->reencrypt($listed[0]));

        $this->assertSame('{enc:'.$this->retired->version.'.1}', $listed[0]->keys);
        $this->assertTrue($again);
        $this->assertFalse($twice);
        $after = DB::table('audit_sensitive_values')->where('public_id', $before->public_id)->first();
        $this->assertNotNull($after);
        $this->assertStringStartsWith('{enc:'.($this->retired->version + 1).'.1}', (string) $after->encrypted_values);
        $this->assertSame([$before->audit_entry_id, $before->record_kind, $before->record_public_id, $before->field], [$after->audit_entry_id, $after->record_kind, $after->record_public_id, $after->field]);
        $alone = new Keyring($this->current, [], $this->app->make(RandomSource::class));
        $this->assertSame(['after' => 'kept-apart@example.org'], json_decode($alone->decrypt(AuditChainWriter::sensitiveValuePurpose(), (string) $after->encrypted_values), true));
        $this->assertEquals($entry, DB::table('audit_entries')->where('id', $before->audit_entry_id)->first());
        $this->assertNotContains($before->public_id, array_map(static fn (StoredSecret $secret): string => $secret->id, $store->underOldKeys()));

        $records = new PersonFieldRecords;
        $records->add(AuditedThing::class);
        $page = (new AuditReader($this->app->make(ConnectionResolverInterface::class), $alone, $records))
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
        $value = DB::table('audit_sensitive_values')->where('record_public_id', $thing->public_id)->first();
        $this->assertNotNull($value);
        $locks = $this->app->make(PostgresNamedLock::class);
        $gate = 'test.gate.'.bin2hex(random_bytes(8));
        $this->assertTrue($locks->takeForSession($gate, 0));
        $other = $this->otherConnection();
        $quoted = static fn (string|int $text): string => (string) pg_escape_literal($other, (string) $text);
        // As the store encrypts a value again: under the record's lock, its row taken out and put back; committed once the gate opens.
        $this->assertTrue(pg_send_query($other, implode('; ', [
            'BEGIN',
            'SELECT pg_advisory_xact_lock(hashtextextended('.$quoted(AuditPath::keptApartValuesLock('auditedThing', $thing->public_id)).', 0))',
            'SELECT 1 FROM audit_sensitive_values WHERE public_id = '.$quoted($value->public_id).' FOR UPDATE',
            'DELETE FROM audit_sensitive_values WHERE public_id = '.$quoted($value->public_id),
            'INSERT INTO audit_sensitive_values (public_id, audit_entry_id, record_kind, record_public_id, field, encrypted_values) VALUES ('
                .implode(', ', [$quoted($value->public_id), $quoted($value->audit_entry_id), $quoted($value->record_kind), $quoted($value->record_public_id), $quoted($value->field), $quoted($value->encrypted_values)]).')',
            'SELECT pg_advisory_xact_lock(hashtextextended('.$quoted($gate).', 0))',
            'COMMIT',
        ])));
        $this->waitUntilWaiting(pg_get_pid($other));
        $this->app->instance(NamedLock::class, new GateOpenedOnFirstLock($locks, $gate));
        $this->app->forgetInstance(AuditPath::class);

        $removed = DB::transaction(fn (): int => $this->app->make(AuditPath::class)->removeSensitiveValues('auditedThing', $thing->public_id));

        $failures = [];
        while (($result = pg_get_result($other)) !== false) {
            if (pg_result_status($result) === PGSQL_FATAL_ERROR) {
                $failures[] = pg_result_error($result);
            }
        }
        pg_close($other);
        $this->assertSame([], $failures, 'The other transaction committed.');
        $this->assertSame(1, $removed);
        $this->assertSame(0, DB::table('audit_sensitive_values')->where('record_public_id', $thing->public_id)->count(), 'The value put back is removed too.');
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

    /**
     * A second connection to the run's database, as another process would have, which can wait while
     * this one goes on.
     */
    private function otherConnection(): Connection
    {
        $other = pg_connect(sprintf(
            'host=%s port=%s dbname=%s user=%s password=%s',
            getenv('MH_DB_HOSTNAME'),
            getenv('MH_DB_PORT'),
            DB::connection()->getDatabaseName(),
            getenv('MH_DB_USERNAME'),
            getenv('MH_DB_PASSWORD'),
        ), PGSQL_CONNECT_FORCE_NEW);
        $this->assertInstanceOf(Connection::class, $other);

        return $other;
    }

    /**
     * Wait until a connection waits on a lock, by asking the database, a bounded number of times.
     *
     * @param  int  $processId  The connection's server process.
     */
    private function waitUntilWaiting(int $processId): void
    {
        for ($asked = 0; $asked < 20000; $asked++) {
            if ((int) DB::selectOne('SELECT count(*) AS waiting FROM pg_locks WHERE pid = ? AND NOT granted', [$processId])->waiting > 0) {
                return;
            }
        }
        $this->fail('The other connection never came to wait at the gate.');
    }
}
