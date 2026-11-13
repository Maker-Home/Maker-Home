<?php

declare(strict_types=1);

namespace Tests\Feature\Audit;

use App\Contracts\ActorContext;
use App\Services\Audit\AuditChainWriter;
use App\Services\Audit\AuditPath;
use App\Support\Audit\AuditPathViolation;
use App\Support\Secrets\Keyring;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedThing;
use Tests\Support\Audit\AuditTestTables;
use Tests\Support\Audit\Things;
use Tests\Support\Audit\UndeclaredThing;
use Tests\Support\FakeActorContext;
use Tests\TestCase;

/**
 * A record is written only through the audit path, and each write leaves its entry as its fields'
 * classes allow (docs/design.md AUD-1, AUD-9).
 */
final class AuditedWriteTest extends TestCase
{
    private FakeActorContext $actors;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        AuditTestTables::ensure();
        $this->actors = new FakeActorContext(FakeActorContext::person());
        $this->app->instance(ActorContext::class, $this->actors);
    }

    public function test_a_save_outside_a_transaction_is_refused_and_writes_nothing(): void
    {
        $name = 'outside-'.bin2hex(random_bytes(4));

        try {
            (new AuditedThing(['name' => $name]))->save();
            $this->fail('The save was not refused.');
        } catch (AuditPathViolation $refusal) {
            $this->assertStringContainsString('inside a database transaction', $refusal->getMessage());
        }
        $this->assertSame(0, DB::table('audit_test_things')->where('name', $name)->count());
    }

    public function test_a_delete_outside_a_transaction_is_refused(): void
    {
        $thing = DB::transaction(fn (): AuditedThing => Things::create(['name' => 'kept']));

        $this->expectException(AuditPathViolation::class);
        $thing->delete();
    }

    public function test_a_save_with_nobody_acting_is_refused(): void
    {
        $this->actors->forget();
        $name = 'nobody-'.bin2hex(random_bytes(4));

        try {
            DB::transaction(fn (): AuditedThing => Things::create(['name' => $name]));
            $this->fail('The save was not refused.');
        } catch (AuditPathViolation $refusal) {
            $this->assertStringContainsString('somebody known to be acting', $refusal->getMessage());
        }
        $this->assertSame(0, DB::table('audit_test_things')->where('name', $name)->count());
    }

    public function test_a_record_made_leaves_one_entry_with_who_did_it_and_its_values(): void
    {
        $thing = DB::transaction(fn (): AuditedThing => Things::create(['name' => 'made', 'contact_email' => 'made@example.org', 'secret_hash' => 'hash-of-made']));

        $entries = $this->entriesOf($thing);
        $this->assertCount(1, $entries);
        $entry = $entries[0];
        $this->assertSame('created', $entry->action);
        $this->assertSame('change', $entry->kind);
        $this->assertSame('auditedThing', $entry->record_kind);
        $this->assertSame('P3rsonActing000000000a', $entry->actor_person_id);
        $this->assertSame('token', $entry->credential_kind);
        $this->assertSame('R3questId0000000000001', $entry->request_id);
        $this->assertSame('203.0.113.7', $entry->stated_address);
        $this->assertSame('192.0.2.1', $entry->connection_address);
        $this->assertSame('frontendKey', $entry->address_vouched_by);
        $changes = $this->changesByField($entry);
        $this->assertEquals(['field' => 'name', 'auditClass' => 'ordinary', 'after' => 'made'], $changes['name']);
        $this->assertEquals(['field' => 'secretHash', 'auditClass' => 'secret'], $changes['secretHash']);
        $this->assertArrayHasKey('valueId', $changes['contactEmail']);
        $this->assertArrayNotHasKey('after', $changes['contactEmail']);
        $this->assertArrayNotHasKey('id', $changes, 'The row key never enters an entry.');
    }

    public function test_an_update_lists_only_the_fields_it_wrote(): void
    {
        $thing = DB::transaction(fn (): AuditedThing => Things::create(['name' => 'before']));
        $this->travel(5)->seconds();

        DB::transaction(function () use ($thing): void {
            $thing->name = 'after';
            $thing->save();
        });

        $entries = $this->entriesOf($thing);
        $this->assertSame(['created', 'updated'], array_column($entries, 'action'));
        $changes = $this->changesByField($entries[1]);
        $this->assertSame(['name', 'updatedAt'], array_keys($changes));
        $this->assertEquals(['field' => 'name', 'auditClass' => 'ordinary', 'before' => 'before', 'after' => 'after'], $changes['name']);
    }

    public function test_a_save_that_changes_nothing_leaves_no_entry(): void
    {
        $thing = DB::transaction(fn (): AuditedThing => Things::create(['name' => 'unchanged']));

        DB::transaction(fn (): bool => $thing->save());

        $this->assertCount(1, $this->entriesOf($thing));
    }

    public function test_a_delete_records_the_values_before(): void
    {
        $thing = DB::transaction(fn (): AuditedThing => Things::create(['name' => 'gone', 'secret_hash' => 'hash-of-gone']));

        DB::transaction(fn (): ?bool => $thing->delete());

        $entries = $this->entriesOf($thing);
        $this->assertSame('deleted', $entries[1]->action);
        $changes = $this->changesByField($entries[1]);
        $this->assertEquals(['field' => 'name', 'auditClass' => 'ordinary', 'before' => 'gone'], $changes['name']);
        $this->assertEquals(['field' => 'secretHash', 'auditClass' => 'secret'], $changes['secretHash']);
    }

    public function test_a_rolled_back_transaction_leaves_no_entry_and_no_row(): void
    {
        $name = 'rolled-'.bin2hex(random_bytes(4));
        $before = DB::table('audit_entries')->count();

        try {
            DB::transaction(function () use ($name): void {
                Things::create(['name' => $name, 'contact_email' => 'rolled@example.org']);
                throw new \RuntimeException('Something after the save failed.');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame($before, DB::table('audit_entries')->count());
        $this->assertSame(0, DB::table('audit_test_things')->where('name', $name)->count());
    }

    public function test_a_rolled_back_savepoint_drops_only_its_own_entries(): void
    {
        [$kept, $dropped] = DB::transaction(function (): array {
            $kept = Things::create(['name' => 'kept-outer']);
            $dropped = null;
            try {
                DB::transaction(function () use (&$dropped): void {
                    $dropped = Things::create(['name' => 'dropped-inner']);
                    throw new \RuntimeException('The inner work failed.');
                });
            } catch (\RuntimeException) {
            }
            DB::transaction(fn (): AuditedThing => Things::create(['name' => 'kept-inner']));

            return [$kept, $dropped];
        });

        $this->assertInstanceOf(AuditedThing::class, $dropped);
        $this->assertCount(1, $this->entriesOf($kept));
        $this->assertCount(0, $this->entriesOf($dropped));
        $this->assertSame(1, DB::table('audit_entries')->join('audit_test_things', 'audit_test_things.public_id', '=', 'audit_entries.record_public_id')
            ->where('audit_test_things.name', 'kept-inner')->count());
    }

    public function test_a_secret_columns_value_appears_nowhere_in_the_trail(): void
    {
        $secret = 'secret-'.bin2hex(random_bytes(12));
        $thing = DB::transaction(fn (): AuditedThing => Things::create(['name' => 'holder', 'contact_email' => 'holder@example.org', 'secret_hash' => $secret]));
        DB::transaction(function () use ($thing, $secret): void {
            $thing->secret_hash = $secret.'-replaced';
            $thing->save();
        });
        DB::transaction(fn (): ?bool => $thing->delete());

        $entryText = json_encode(DB::table('audit_entries')->get()->all(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($secret, $entryText);
        $keyring = $this->app->make(Keyring::class);
        foreach (DB::table('audit_sensitive_values')->pluck('encrypted_values') as $encrypted) {
            $this->assertIsString($encrypted);
            $this->assertStringNotContainsString($secret, $encrypted);
            $this->assertStringNotContainsString($secret, $keyring->decrypt(AuditChainWriter::sensitiveValuePurpose(), $encrypted));
        }
        $this->assertSame(3, count($this->entriesOf($thing)));
    }

    public function test_a_sensitive_value_is_kept_apart_encrypted_and_can_be_removed(): void
    {
        $email = 'apart-'.bin2hex(random_bytes(4)).'@example.org';
        $thing = DB::transaction(fn (): AuditedThing => Things::create(['name' => 'apart', 'contact_email' => $email]));

        $valueId = $this->changesByField($this->entriesOf($thing)[0])['contactEmail']['valueId'];
        $this->assertSame('contactEmail', DB::table('audit_sensitive_values')->where('public_id', $valueId)->value('field'));
        $stored = DB::table('audit_sensitive_values')->where('public_id', $valueId)->value('encrypted_values');
        $this->assertIsString($stored);
        $this->assertStringStartsWith('{enc:', $stored);
        $this->assertStringNotContainsString($email, json_encode(DB::table('audit_entries')->get()->all(), JSON_THROW_ON_ERROR));
        $plain = $this->app->make(Keyring::class)->decrypt(AuditChainWriter::sensitiveValuePurpose(), $stored);
        $this->assertSame(['after' => $email], json_decode($plain, true));

        $removed = DB::transaction(fn (): int => $this->app->make(AuditPath::class)->removeSensitiveValues('auditedThing', $thing->public_id));

        $this->assertSame(1, $removed);
        $this->assertSame(0, DB::table('audit_sensitive_values')->where('public_id', $valueId)->count());
        $entries = $this->entriesOf($thing);
        $this->assertSame(['created', 'sensitiveValuesRemoved'], array_column($entries, 'action'));
        $this->assertEquals([['field' => 'contactEmail', 'auditClass' => 'sensitive']], json_decode($entries[1]->changes, true));
    }

    public function test_removing_sensitive_values_outside_a_transaction_is_refused(): void
    {
        $this->expectException(AuditPathViolation::class);
        $this->app->make(AuditPath::class)->removeSensitiveValues('auditedThing', 'N0SuchThing00000000000');
    }

    public function test_a_column_with_no_audit_class_is_refused_at_the_save(): void
    {
        $this->expectException(AuditPathViolation::class);
        $this->expectExceptionMessage('nickname');
        DB::transaction(fn (): UndeclaredThing => Things::createUndeclared(['name' => 'undeclared', 'nickname' => 'nick']));
    }

    public function test_a_write_from_the_command_line_names_the_host_the_account_and_the_person(): void
    {
        $this->actors->actAs(FakeActorContext::commandLine());

        $thing = DB::transaction(fn (): AuditedThing => Things::create(['name' => 'from the shell']));

        $entry = $this->entriesOf($thing)[0];
        $this->assertSame(['commandLine', 'commandLine', 'P3rsonFor000000000001a', 'server-host', 'operator'],
            [$entry->actor_origin, $entry->actor_kind, $entry->for_person_id, $entry->host, $entry->system_account]);
    }

    /**
     * The entries of one record, oldest first.
     *
     * @param  AuditedThing  $thing  The record.
     * @return list<object{action: string, kind: string, record_kind: string, changes: string, actor_person_id: ?string, credential_kind: string, request_id: ?string, stated_address: ?string, connection_address: ?string, address_vouched_by: string, actor_origin: string, actor_kind: string, for_person_id: ?string, host: ?string, system_account: ?string}>
     */
    private function entriesOf(AuditedThing $thing): array
    {
        /** @var list<object{action: string, kind: string, record_kind: string, changes: string, actor_person_id: ?string, credential_kind: string, request_id: ?string, stated_address: ?string, connection_address: ?string, address_vouched_by: string, actor_origin: string, actor_kind: string, for_person_id: ?string, host: ?string, system_account: ?string}> $entries */
        $entries = DB::table('audit_entries')->where('record_public_id', $thing->public_id)->orderBy('sequence')->get()->all();

        return $entries;
    }

    /**
     * An entry's changes, by field.
     *
     * @param  object{changes: string}  $entry  The entry.
     * @return array<string, array<string, mixed>>
     */
    private function changesByField(object $entry): array
    {
        /** @var list<array<string, mixed>&array{field: string}> $changes */
        $changes = json_decode($entry->changes, true, 8, JSON_THROW_ON_ERROR);

        return array_column($changes, null, 'field');
    }
}
