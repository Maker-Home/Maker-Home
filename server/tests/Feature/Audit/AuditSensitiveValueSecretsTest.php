<?php

declare(strict_types=1);

namespace Tests\Feature\Audit;

use App\Contracts\ActorContext;
use App\Contracts\RandomSource;
use App\Services\Audit\AuditChainWriter;
use App\Services\Audit\AuditPath;
use App\Services\Audit\AuditReader;
use App\Services\Audit\AuditSensitiveValueSecrets;
use App\Support\Audit\AuditFieldChange;
use App\Support\Audit\AuditFilter;
use App\Support\Audit\AuditPage;
use App\Support\Audit\PersonFieldRecords;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\MasterKey;
use App\Support\Settings\StoredSecret;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedThing;
use Tests\Support\Audit\AuditTestTables;
use Tests\Support\Audit\FixedAuditReadAllowance;
use Tests\Support\Audit\Things;
use Tests\Support\FakeActorContext;
use Tests\TestCase;

/**
 * The audit trail's kept-apart values are encrypted again under a new master key (docs/design.md SEC-64,
 * AUD-6, AUD-9): each keeps its id, its entry, its record and its field, the entry and its fingerprint
 * are not touched, and the value reads the same under the new key alone.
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
        return new AuditSensitiveValueSecrets($this->app->make(ConnectionResolverInterface::class), $this->replaced);
    }
}
