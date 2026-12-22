<?php

declare(strict_types=1);

namespace Tests\Feature\Audit;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Services\Audit\AuditChainVerifier;
use App\Services\Audit\AuditChainWriter;
use App\Services\Audit\AuditedConnection;
use App\Services\Audit\AuditPath;
use App\Support\Audit\AuditPathViolation;
use App\Support\Audit\RecordGone;
use App\Support\Database\PostgresNamedLock;
use App\Support\Secrets\Keyring;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\ApiTestCase;
use Tests\Support\Audit\AuditedThing;
use Tests\Support\Audit\AuditTestTables;
use Tests\Support\Audit\ChainLockRefusedOnce;
use Tests\Support\Audit\Things;
use Tests\Support\Audit\UndeclaredThing;
use Tests\Support\FakeActorContext;
use Tests\Support\TableText;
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
        $this->swap(ActorContext::class, $this->actors);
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
        $this->assertSame('change', $entry->type);
        $this->assertSame('auditedThing', $entry->record_type);
        $this->assertSame('P3rsonAc', $entry->actor_person_id);
        $this->assertSame('token', $entry->credential_type);
        $this->assertSame('R3questI', $entry->request_id);
        $this->assertSame('203.0.113.7', $entry->stated_address);
        $this->assertSame('192.0.2.50', $entry->connection_address);
        $this->assertSame('frontendKey', $entry->address_vouched_by);
        $changes = $this->changesByField($entry);
        $this->assertEquals(['field' => 'name', 'auditClass' => 'ordinary', 'after' => 'made'], ApiTestCase::withoutTags($changes['name']));
        $this->assertEquals(['field' => 'secretHash', 'auditClass' => 'secret'], ApiTestCase::withoutTags($changes['secretHash']));
        $this->assertArrayHasKey('valueId', $changes['contactEmail']);
        $this->assertArrayNotHasKey('after', $changes['contactEmail']);
        $this->assertArrayNotHasKey('id', $changes, 'The row key never enters an entry.');
        $this->assertArrayNotHasKey('createdAt', $changes, 'A timestamp is bookkeeping and never enters an entry.');
        $this->assertArrayNotHasKey('updatedAt', $changes);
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
        $this->assertSame(['name'], array_keys($changes), 'The updated-at written with it is not a change.');
        $this->assertEquals(['field' => 'name', 'auditClass' => 'ordinary', 'before' => 'before', 'after' => 'after'], ApiTestCase::withoutTags($changes['name']));
    }

    public function test_a_save_that_changes_nothing_leaves_no_entry(): void
    {
        $thing = DB::transaction(fn (): AuditedThing => Things::create(['name' => 'unchanged']));

        DB::transaction(fn (): bool => $thing->save());

        $this->assertCount(1, $this->entriesOf($thing));
    }

    public function test_a_write_of_the_timestamp_alone_leaves_no_entry_and_commits(): void
    {
        $thing = DB::transaction(fn (): AuditedThing => Things::create(['name' => 'touched']));
        $this->travel(5)->seconds();

        $before = DB::table('audit_test_things')->where('id', $thing->id)->value('updated_at');

        DB::transaction(fn (): bool => $thing->touch());

        $this->assertCount(1, $this->entriesOf($thing));
        $this->assertNotSame($before, DB::table('audit_test_things')->where('id', $thing->id)->value('updated_at'), 'The write committed.');
    }

    public function test_a_column_the_model_declares_excluded_never_enters_an_entry(): void
    {
        $thing = DB::transaction(fn (): AuditedThing => Things::create(['name' => 'looked-up', 'looked_up_at' => 'first']));
        DB::transaction(function () use ($thing): void {
            $thing->looked_up_at = 'second';
            $thing->save();
        });
        DB::transaction(function () use ($thing): void {
            $thing->looked_up_at = 'third';
            $thing->name = 'looked-up-again';
            $thing->save();
        });
        DB::transaction(fn (): ?bool => $thing->delete());

        $entries = $this->entriesOf($thing);
        $this->assertSame(['created', 'updated', 'deleted'], array_column($entries, 'action'), 'The write of the excluded column alone left none.');
        foreach ($entries as $entry) {
            $this->assertArrayNotHasKey('lookedUpAt', $this->changesByField($entry));
        }
    }

    public function test_a_record_made_and_changed_in_one_transaction_is_one_entry_with_the_values_that_committed(): void
    {
        $thing = DB::transaction(function (): AuditedThing {
            $thing = Things::create(['name' => 'first']);
            $thing->name = 'second';
            $thing->contact_email = 'second@example.org';
            $thing->save();
            try {
                DB::transaction(function () use ($thing): void {
                    $thing->name = 'rolled back';
                    $thing->save();
                    throw new \RuntimeException('The inner work failed.');
                });
            } catch (\RuntimeException) {
            }

            return $thing;
        });

        $entries = $this->entriesOf($thing);
        $this->assertSame(['created'], array_column($entries, 'action'));
        $changes = $this->changesByField($entries[0]);
        $this->assertEquals(['field' => 'name', 'auditClass' => 'ordinary', 'after' => 'second'], ApiTestCase::withoutTags($changes['name']), 'The savepoint rolled back, so the value before it stands.');
        $this->assertArrayHasKey('valueId', $changes['contactEmail']);
    }

    public function test_an_update_after_a_released_savepoints_update_of_a_record_made_in_the_transaction_stays_its_own_entry(): void
    {
        $thing = DB::transaction(function (): AuditedThing {
            $thing = Things::create(['name' => 'made']);
            DB::transaction(function () use ($thing): void {
                $thing->name = 'inside';
                $thing->save();
            });
            $thing->name = 'committed';
            $thing->save();

            return $thing;
        });

        $entries = $this->entriesOf($thing);
        $this->assertSame(['created', 'updated', 'updated'], array_column($entries, 'action'), 'Once the savepoint\'s update is held, the creation is not the newest entry of the record, so nothing folds past it.');
        $this->assertSame('made', $this->changesByField($entries[0])['name']['after']);
        $this->assertSame(['made', 'inside'], [$this->changesByField($entries[1])['name']['before'], $this->changesByField($entries[1])['name']['after']]);
        $this->assertSame(['inside', 'committed'], [$this->changesByField($entries[2])['name']['before'], $this->changesByField($entries[2])['name']['after']]);
    }

    public function test_a_record_made_and_changed_by_another_actor_in_one_transaction_is_two_entries(): void
    {
        $thing = DB::transaction(function (): AuditedThing {
            $thing = Things::create(['name' => 'made']);
            $this->actors->actingAs(FakeActorContext::job(), function () use ($thing): void {
                $thing->name = 'changed by the system';
                $thing->save();
            });

            return $thing;
        });

        $entries = $this->entriesOf($thing);
        $this->assertSame(['created', 'updated'], array_column($entries, 'action'));
        $this->assertSame(['person', 'system'], array_column($entries, 'actor_type'));
    }

    public function test_a_delete_records_the_values_before(): void
    {
        $thing = DB::transaction(fn (): AuditedThing => Things::create(['name' => 'gone', 'secret_hash' => 'hash-of-gone']));

        DB::transaction(fn (): ?bool => $thing->delete());

        $entries = $this->entriesOf($thing);
        $this->assertSame('deleted', $entries[1]->action);
        $changes = $this->changesByField($entries[1]);
        $this->assertEquals(['field' => 'name', 'auditClass' => 'ordinary', 'before' => 'gone'], ApiTestCase::withoutTags($changes['name']));
        $this->assertEquals(['field' => 'secretHash', 'auditClass' => 'secret'], ApiTestCase::withoutTags($changes['secretHash']));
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

        $this->assertFalse(TableText::anyHolds(['audit_entries'], $secret));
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
        $this->assertFalse(TableText::anyHolds(['audit_entries'], $email));
        $plain = $this->app->make(Keyring::class)->decrypt(AuditChainWriter::sensitiveValuePurpose(), $stored);
        $this->assertSame(['after' => $email], ApiTestCase::withoutTags(json_decode($plain, true)));

        $removed = DB::transaction(fn (): int => $this->app->make(AuditPath::class)->removeSensitiveValues('auditedThing', $thing->public_id));

        $this->assertSame(1, $removed);
        $this->assertSame(0, DB::table('audit_sensitive_values')->where('public_id', $valueId)->count());
        $entries = $this->entriesOf($thing);
        $this->assertSame(['created', 'sensitiveValuesRemoved'], array_column($entries, 'action'));
        $this->assertEquals([['field' => 'contactEmail', 'auditClass' => 'sensitive']], ApiTestCase::withoutTags(json_decode($entries[1]->changes, true)));
        $verdict = $this->app->make(AuditChainVerifier::class)->verify();
        $this->assertTrue($verdict->isWhole(), (string) $verdict->reason);

        $again = DB::transaction(fn (): int => $this->app->make(AuditPath::class)->removeSensitiveValues('auditedThing', $thing->public_id));
        $this->assertSame(0, $again);
        $this->assertCount(2, $this->entriesOf($thing), 'Removing nothing is no entry.');
    }

    public function test_removing_sensitive_values_outside_a_transaction_is_refused(): void
    {
        $this->expectException(AuditPathViolation::class);
        $this->app->make(AuditPath::class)->removeSensitiveValues('auditedThing', 'N0SuchTh');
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
        $this->assertSame(['commandLine', 'commandLine', 'P3rsonFo', 'server-host', 'operator'],
            [$entry->actor_origin, $entry->actor_type, $entry->for_person_id, $entry->host, $entry->system_account]);
    }

    public function test_an_entry_that_cannot_be_written_at_a_manual_commit_leaves_nothing_and_the_next_save_is_recorded(): void
    {
        $this->refuseTheChainLockOnce();
        $name = 'unwritten-'.bin2hex(random_bytes(4));

        DB::beginTransaction();
        Things::create(['name' => $name]);
        try {
            DB::commit();
            $this->fail('The commit went ahead without its entry.');
        } catch (\RuntimeException $failure) {
            $this->assertStringContainsString('lock was not free', $failure->getMessage());
        }

        $this->assertNothingLeftOf($name);
        $next = DB::transaction(fn (): AuditedThing => Things::create(['name' => $name.'-next']));
        $this->assertCount(1, $this->entriesOf($next));
    }

    public function test_an_entry_that_cannot_be_written_in_a_transaction_closure_leaves_nothing_and_the_next_save_is_recorded(): void
    {
        $this->refuseTheChainLockOnce();
        $name = 'unwritten-'.bin2hex(random_bytes(4));

        try {
            DB::transaction(fn (): AuditedThing => Things::create(['name' => $name]));
            $this->fail('The commit went ahead without its entry.');
        } catch (\RuntimeException $failure) {
            $this->assertStringContainsString('lock was not free', $failure->getMessage());
        }

        $this->assertNothingLeftOf($name);
        $next = DB::transaction(fn (): AuditedThing => Things::create(['name' => $name.'-next']));
        $this->assertCount(1, $this->entriesOf($next));
    }

    public function test_a_save_committed_by_hand_leaves_its_row_and_one_entry(): void
    {
        DB::beginTransaction();
        $thing = Things::create(['name' => 'by-hand']);
        DB::commit();

        $this->assertSame(1, DB::table('audit_test_things')->where('public_id', $thing->public_id)->count());
        $this->assertSame(['created'], array_column($this->entriesOf($thing), 'action'));
    }

    public function test_saves_in_a_nested_transaction_committed_by_hand_are_each_recorded_once(): void
    {
        DB::beginTransaction();
        $outer = Things::create(['name' => 'outer-by-hand']);
        DB::beginTransaction();
        $inner = Things::create(['name' => 'inner-by-hand']);
        DB::commit();
        DB::commit();

        $this->assertSame(['created'], array_column($this->entriesOf($outer), 'action'));
        $this->assertSame(['created'], array_column($this->entriesOf($inner), 'action'));
    }

    public function test_a_released_savepoints_entry_survives_a_later_siblings_rollback(): void
    {
        $name = 'sibling-'.bin2hex(random_bytes(4));
        [$keptFirst, $thrown] = DB::transaction(function () use ($name): array {
            $keptFirst = DB::transaction(fn (): AuditedThing => Things::create(['name' => $name.'-kept-first']));
            $thrown = null;
            try {
                DB::transaction(function () use (&$thrown, $name): void {
                    $thrown = Things::create(['name' => $name.'-thrown']);
                    throw new \RuntimeException('The sibling failed.');
                });
            } catch (\RuntimeException) {
            }

            return [$keptFirst, $thrown];
        });

        $this->assertInstanceOf(AuditedThing::class, $thrown);
        $this->assertSame(1, DB::table('audit_test_things')->where('public_id', $keptFirst->public_id)->count());
        $this->assertCount(1, $this->entriesOf($keptFirst));
        $this->assertCount(0, $this->entriesOf($thrown));
    }

    public function test_a_record_saved_by_a_listener_as_the_transaction_commits_is_recorded(): void
    {
        $name = 'committing-'.bin2hex(random_bytes(4));
        $saved = null;
        Event::listen(TransactionCommitting::class, function () use (&$saved, $name): void {
            $saved ??= Things::create(['name' => $name]);
        });

        DB::transaction(fn (): AuditedThing => Things::create(['name' => $name.'-outer']));

        $this->assertInstanceOf(AuditedThing::class, $saved);
        $this->assertSame(1, DB::table('audit_test_things')->where('name', $name)->count());
        $this->assertSame(['created'], array_column($this->entriesOf($saved), 'action'));
    }

    public function test_the_values_before_are_the_stored_ones_not_those_the_model_was_loaded_with(): void
    {
        $thing = DB::transaction(fn (): AuditedThing => Things::create(['name' => 'first']));
        $stale = Things::find($thing->id);
        $alsoStale = Things::find($thing->id);
        $this->travel(5)->seconds();

        DB::transaction(function () use ($thing): void {
            $thing->name = 'second';
            $thing->save();
        });
        $this->travel(5)->seconds();
        DB::transaction(function () use ($stale): void {
            $stale->name = 'third';
            $stale->save();
        });
        $this->travel(5)->seconds();
        DB::transaction(function () use ($alsoStale): void {
            $alsoStale->name = 'third';
            $alsoStale->save();
        });

        $entries = $this->entriesOf($thing);
        $this->assertSame(['created', 'updated', 'updated'], array_column($entries, 'action'), 'A value already stored is no change, so the last write leaves no entry.');
        $this->assertEquals(['field' => 'name', 'auditClass' => 'ordinary', 'before' => 'second', 'after' => 'third'], ApiTestCase::withoutTags($this->changesByField($entries[2])['name']));
    }

    public function test_an_update_or_a_delete_of_a_row_another_caller_removed_is_refused_and_leaves_no_entry(): void
    {
        $thing = DB::transaction(fn (): AuditedThing => Things::create(['name' => 'removed-under']));
        $stale = Things::find($thing->id);
        DB::transaction(fn (): ?bool => $thing->delete());

        foreach (['update' => function () use ($stale): void {
            $stale->name = 'too late';
            $stale->save();
        }, 'delete' => function () use ($stale): void {
            $stale->delete();
        }] as $way => $write) {
            try {
                DB::transaction($write);
                $this->fail("The {$way} of a removed row went ahead.");
            } catch (RecordGone $refusal) {
                $this->assertStringContainsString('no longer stored', $refusal->getMessage());
            }
        }

        $this->assertSame(['created', 'deleted'], array_column($this->entriesOf($thing), 'action'));
    }

    public function test_a_model_loaded_without_its_public_id_is_refused_and_a_delete_lists_every_stored_value(): void
    {
        $thing = DB::transaction(fn (): AuditedThing => Things::create(['name' => 'partly-loaded', 'contact_email' => 'partly@example.org']));
        $nameless = Things::find($thing->id, ['id', 'name']);
        foreach (['update' => function () use ($nameless): void {
            $nameless->name = 'changed';
            $nameless->save();
        }, 'delete' => function () use ($nameless): void {
            $nameless->delete();
        }] as $way => $write) {
            try {
                DB::transaction($write);
                $this->fail("The {$way} of a model with no public id went ahead.");
            } catch (AuditPathViolation $refusal) {
                $this->assertStringContainsString('without its public id', $refusal->getMessage());
            }
        }

        $partial = Things::find($thing->id, ['id', 'public_id']);
        DB::transaction(fn (): ?bool => $partial->delete());

        $entries = $this->entriesOf($thing);
        $this->assertSame(['created', 'deleted'], array_column($entries, 'action'));
        $changes = $this->changesByField($entries[1]);
        $this->assertEquals(['field' => 'name', 'auditClass' => 'ordinary', 'before' => 'partly-loaded'], ApiTestCase::withoutTags($changes['name']));
        $this->assertArrayHasKey('valueId', $changes['contactEmail']);
        $this->assertArrayNotHasKey('createdAt', $changes, 'Every stored value but the excluded timestamps.');
    }

    public function test_a_change_of_the_row_key_is_refused(): void
    {
        $thing = DB::transaction(fn (): AuditedThing => Things::create(['name' => 'keyed']));
        $thing->id = $thing->id + 1000000;

        $this->expectException(AuditPathViolation::class);
        $this->expectExceptionMessage('row key');
        DB::transaction(fn (): bool => $thing->save());
    }

    public function test_a_row_written_by_a_save_that_then_failed_cannot_commit_without_its_entry(): void
    {
        $name = 'failed-after-'.bin2hex(random_bytes(4));
        Event::listen('eloquent.created: '.AuditedThing::class, static function () use ($name): void {
            throw new \RuntimeException("The listener after {$name} failed.");
        });

        DB::beginTransaction();
        try {
            Things::create(['name' => $name]);
        } catch (\RuntimeException) {
        }
        try {
            DB::commit();
            $this->fail('A row with no entry committed.');
        } catch (AuditPathViolation $refusal) {
            $this->assertStringContainsString('without its audit entry', $refusal->getMessage());
        }

        $this->assertNothingLeftOf($name);
    }

    public function test_a_save_cancelled_after_a_listener_used_its_opening_cannot_commit(): void
    {
        $name = 'cancelled-'.bin2hex(random_bytes(4));
        Event::listen('eloquent.creating: '.AuditedThing::class, static function () use ($name): bool {
            DB::insert('insert into "audit_test_things" ("public_id", "name") values (?, ?)', ['Sm4ggled'.substr(bin2hex(random_bytes(7)), 0, 14), $name]);

            return false;
        });

        try {
            DB::transaction(fn (): bool => (new AuditedThing(['name' => $name.'-cancelled']))->save());
            $this->fail('A row with no entry committed.');
        } catch (AuditPathViolation $refusal) {
            $this->assertStringContainsString('without its audit entry', $refusal->getMessage());
        }

        $this->assertNothingLeftOf($name);
    }

    public function test_a_failure_marked_inside_a_savepoint_that_was_rolled_back_lets_the_rest_commit(): void
    {
        $name = 'marked-inner-'.bin2hex(random_bytes(4));
        Event::listen('eloquent.created: '.AuditedThing::class, static function (AuditedThing $made) use ($name): void {
            if ($made->name === $name) {
                throw new \RuntimeException('The inner listener failed.');
            }
        });

        $kept = DB::transaction(function () use ($name): AuditedThing {
            try {
                DB::transaction(fn (): AuditedThing => Things::create(['name' => $name]));
            } catch (\RuntimeException) {
            }

            return Things::create(['name' => $name.'-kept']);
        });

        $this->assertSame(0, DB::table('audit_test_things')->where('name', $name)->count());
        $this->assertCount(1, $this->entriesOf($kept));
    }

    public function test_an_update_does_not_wait_on_a_row_being_inserted_that_refers_to_the_record_and_a_delete_does(): void
    {
        $thing = DB::transaction(fn (): AuditedThing => Things::create(['name' => 'referred']));
        $other = $this->otherConnection();
        $other->beginTransaction();
        $other->prepare('SELECT id FROM audit_test_things WHERE id = ? FOR KEY SHARE')->execute([$thing->id]);

        try {
            DB::transaction(function () use ($thing): void {
                DB::statement("SET LOCAL lock_timeout = '200ms'");
                $thing->name = 'updated while referred';
                $thing->save();
            });
            try {
                DB::transaction(function () use ($thing): void {
                    DB::statement("SET LOCAL lock_timeout = '200ms'");
                    $thing->delete();
                });
                $this->fail('The delete did not wait for the row that refers to the record.');
            } catch (QueryException $waited) {
                $this->assertSame('55P03', $waited->errorInfo[0] ?? null, $waited->getMessage());
            }
        } finally {
            $other->rollBack();
        }

        $this->assertSame('updated while referred', DB::table('audit_test_things')->where('id', $thing->id)->value('name'));
        $this->assertSame(['created', 'updated'], array_column($this->entriesOf($thing), 'action'));
    }

    public function test_a_value_with_no_stored_form_is_refused_before_any_statement(): void
    {
        $thing = DB::transaction(fn (): AuditedThing => Things::create(['name' => 'raw-before']));

        DB::beginTransaction();
        try {
            $thing->setAttribute('name', DB::raw("name || '-raw'"));
            $thing->save();
            $this->fail('A raw expression was written.');
        } catch (AuditPathViolation $refusal) {
            $this->assertStringContainsString('cannot record name', $refusal->getMessage());
        }
        DB::commit();

        $this->assertSame('raw-before', DB::table('audit_test_things')->where('id', $thing->id)->value('name'));
        $this->assertSame(['created'], array_column($this->entriesOf($thing), 'action'));
    }

    public function test_a_row_whose_entry_could_not_be_made_after_its_statement_cannot_commit(): void
    {
        $name = 'unmade-entry-'.bin2hex(random_bytes(4));
        Event::listen('eloquent.created: '.AuditedThing::class, static function (AuditedThing $made) use ($name): void {
            if ($made->name === $name) {
                $made->setAttribute('name', DB::raw("'changed after the statement'"));
            }
        });

        DB::beginTransaction();
        try {
            Things::create(['name' => $name]);
            $this->fail('An entry was made of a value with no stored form.');
        } catch (\InvalidArgumentException $failure) {
            $this->assertStringContainsString('no stored form', $failure->getMessage());
        }
        try {
            DB::commit();
            $this->fail('A row with no entry committed.');
        } catch (AuditPathViolation $refusal) {
            $this->assertStringContainsString('without its audit entry', $refusal->getMessage());
        }

        $this->assertNothingLeftOf($name);
    }

    public function test_a_committing_listener_that_fails_rolls_the_whole_transaction_back(): void
    {
        $name = 'listener-fails-'.bin2hex(random_bytes(4));
        Event::listen(TransactionCommitting::class, static function (): never {
            throw new \RuntimeException('The committing listener failed.');
        });

        try {
            DB::transaction(fn (): AuditedThing => Things::create(['name' => $name]));
            $this->fail('The commit went ahead past a failed listener.');
        } catch (\RuntimeException $failure) {
            $this->assertSame('The committing listener failed.', $failure->getMessage());
        }

        $this->assertNothingLeftOf($name);
        Event::forget(TransactionCommitting::class);
        $next = DB::transaction(fn (): AuditedThing => Things::create(['name' => $name.'-next']));
        $this->assertCount(1, $this->entriesOf($next));
    }

    /**
     * A second connection to the run's database, as another process would have.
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
     * Make the next commit's entries fail to be written, as when another commit holds the chain's lock
     * for the whole wait.
     */
    private function refuseTheChainLockOnce(): void
    {
        $this->swap(NamedLock::class, new ChainLockRefusedOnce($this->app->make(PostgresNamedLock::class)));
        $this->app->forgetInstance(AuditChainWriter::class);
    }

    /**
     * Assert that a failed commit left no row of that name, no entry and no transaction behind.
     *
     * @param  string  $name  The name the test's records were made with.
     */
    private function assertNothingLeftOf(string $name): void
    {
        $connection = DB::connection();
        $this->assertInstanceOf(AuditedConnection::class, $connection);
        $this->assertSame(0, $connection->transactionLevel());
        $this->assertSame(0, $connection->heldAuditEntryCount());
        $this->assertSame(0, DB::table('audit_test_things')->where('name', 'like', $name.'%')->count());
        $this->assertSame(0, DB::table('audit_entries')->join('audit_test_things', 'audit_test_things.public_id', '=', 'audit_entries.record_public_id')
            ->where('audit_test_things.name', 'like', $name.'%')->count());
    }

    /**
     * The entries of one record, oldest first.
     *
     * @param  AuditedThing  $thing  The record.
     * @return list<object{action: string, type: string, record_type: string, changes: string, actor_person_id: ?string, credential_type: string, request_id: ?string, stated_address: ?string, connection_address: ?string, address_vouched_by: string, actor_origin: string, actor_type: string, for_person_id: ?string, host: ?string, system_account: ?string}>
     */
    private function entriesOf(AuditedThing $thing): array
    {
        /** @var list<object{action: string, type: string, record_type: string, changes: string, actor_person_id: ?string, credential_type: string, request_id: ?string, stated_address: ?string, connection_address: ?string, address_vouched_by: string, actor_origin: string, actor_type: string, for_person_id: ?string, host: ?string, system_account: ?string}> $entries */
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
