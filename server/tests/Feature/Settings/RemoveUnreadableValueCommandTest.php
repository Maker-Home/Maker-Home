<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Contracts\ActorContext;
use App\Contracts\OperatorFacts;
use App\Contracts\RandomSource;
use App\Contracts\SettingsReader;
use App\Enums\WorkingTable;
use App\Services\Api\IdempotencyKeyStore;
use App\Services\Audit\WorkingStore;
use App\Support\Api\IdempotencyClaim;
use App\Support\PublicIdGenerator;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\MasterKey;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Audit\AuditedThing;
use Tests\Support\Audit\AuditTestTables;
use Tests\Support\Audit\Things;
use Tests\Support\FakeActorContext;
use Tests\Support\FixedOperatorFacts;
use Tests\Support\Settings\SystemAdminFor;
use Tests\TestCase;

/**
 * The one-off remove-unreadable-value (docs/design.md SEC-64): a value the audit trail keeps apart, or a
 * kept idempotent answer, that no key this process holds decrypts is removed, the first through the audit
 * path with an entry naming its field and for the person named; a value that decrypts, and an id that
 * names nothing, are refused; a dry run removes nothing.
 */
final class RemoveUnreadableValueCommandTest extends TestCase
{
    public function test_a_kept_apart_value_no_key_decrypts_is_removed_with_an_entry_and_one_that_decrypts_is_refused(): void
    {
        AuditTestTables::ensure();
        $thing = $this->acting(static fn (): AuditedThing => DB::transaction(static fn (): AuditedThing => Things::create(['name' => 'lost key', 'contact_email' => 'lost-key@example.org'])));
        $valueId = (string) DB::table('audit_sensitive_values')->where('record_public_id', $thing->public_id)->value('public_id');
        $made = $this->app->make(Keyring::class);
        $next = MasterKey::fromText(($made->currentMasterVersion() + 1).':'.bin2hex(random_bytes(MasterKey::BYTES)));
        $this->app->instance(OperatorFacts::class, new FixedOperatorFacts('server-host', 'operator'));
        $admin = SystemAdminFor::make($this->app);
        $retiredText = config('app.keyring.master_key');
        $this->assertIsString($retiredText);

        $this->useKeyring(new Keyring($next, [MasterKey::fromText($retiredText)], $this->app->make(RandomSource::class)));
        [$refusedExit, $refused] = $this->runCommand('mh:oneoff:remove-unreadable-value', ['store' => 'keptApartValue', 'valueId' => $valueId, '--dry-run' => 'no', '--for' => $admin->public_id]);
        $this->useKeyring(new Keyring($next, [], $this->app->make(RandomSource::class)));
        [$dryExit, $dry] = $this->runCommand('mh:oneoff:remove-unreadable-value', ['store' => 'keptApartValue', 'valueId' => $valueId]);
        $keptByDryRun = DB::table('audit_sensitive_values')->where('public_id', $valueId)->count();
        [$exit, $output] = $this->runCommand('mh:oneoff:remove-unreadable-value', ['store' => 'keptApartValue', 'valueId' => $valueId, '--dry-run' => 'no', '--for' => $admin->public_id]);
        [$noneExit, $none] = $this->runCommand('mh:oneoff:remove-unreadable-value', ['store' => 'keptApartValue', 'valueId' => $valueId, '--dry-run' => 'no', '--for' => $admin->public_id]);
        $this->useKeyring($made);

        $this->assertSame(1, $refusedExit);
        $this->assertStringContainsString('decrypts with the keys this process holds', $refused);
        $this->assertSame(0, $dryExit, $dry);
        $this->assertStringContainsString('Dry run: nothing was written.', $dry);
        $this->assertSame(1, $keptByDryRun);
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Removed '.$valueId.'.', $output);
        $this->assertSame(0, DB::table('audit_sensitive_values')->where('public_id', $valueId)->count());
        $entry = DB::table('audit_entries')->where('record_public_id', $thing->public_id)->orderByDesc('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame('sensitiveValuesRemoved', $entry->action);
        $this->assertSame($admin->public_id, $entry->for_person_id);
        $this->assertStringContainsString('"field":"contactEmail"', str_replace(' ', '', (string) $entry->changes));
        $this->assertSame(1, $noneExit);
        $this->assertStringContainsString('No such value in keptApartValue', $none);
    }

    public function test_a_kept_answer_no_key_decrypts_is_removed_and_its_key_is_free(): void
    {
        $claim = new IdempotencyClaim($this->app->make(PublicIdGenerator::class)->next()->value, 'sampleOperation', 'key-'.bin2hex(random_bytes(6)), 'fingerprint');
        $made = $this->app->make(Keyring::class);
        $lost = new Keyring(MasterKey::fromText(($made->currentMasterVersion() + 1).':'.bin2hex(random_bytes(MasterKey::BYTES))), [], $this->app->make(RandomSource::class));
        DB::transaction(function () use ($lost, $claim): void {
            $this->keeper($lost)->keep($claim, new Response('{"secret":"shown once"}', 201));
        });
        $row = (string) DB::table(WorkingTable::IdempotencyKeys->value)->where('key', $claim->key)->value('id');
        $this->app->instance(OperatorFacts::class, new FixedOperatorFacts('server-host', 'operator'));
        $admin = SystemAdminFor::make($this->app);

        [$exit, $output] = $this->runCommand('mh:oneoff:remove-unreadable-value', ['store' => 'keptAnswer', 'valueId' => $row, '--dry-run' => 'no', '--for' => $admin->public_id]);
        [$unknownExit, $unknown] = $this->runCommand('mh:oneoff:remove-unreadable-value', ['store' => 'settings', 'valueId' => $row, '--dry-run' => 'no', '--for' => $admin->public_id]);

        $this->assertSame(0, $exit, $output);
        $this->assertSame(0, DB::table(WorkingTable::IdempotencyKeys->value)->where('key', $claim->key)->count());
        $this->assertSame(1, $unknownExit);
        $this->assertStringContainsString('The store is keptApartValue or keptAnswer', $unknown);
    }

    /**
     * Run on a keyring from here on, the commands made again.
     *
     * @param  Keyring  $keyring  The keyring.
     */
    private function useKeyring(Keyring $keyring): void
    {
        $this->app->instance(Keyring::class, $keyring);
        /** @var ConsoleKernel $console The application's own kernel, which the contract names. */
        $console = $this->app->make(Kernel::class);
        $console->setArtisan(null);
    }

    /**
     * The working store of kept answers, on a keyring of the test's own.
     *
     * @param  Keyring  $keyring  The keyring.
     */
    private function keeper(Keyring $keyring): IdempotencyKeyStore
    {
        return new IdempotencyKeyStore($this->app->make(WorkingStore::class), $keyring, $this->app->make(ClockInterface::class), $this->app->make(SettingsReader::class));
    }

    /**
     * Do something as a person acting.
     *
     * @template TResult
     *
     * @param  \Closure(): TResult  $work  The work.
     * @return TResult
     */
    private function acting(\Closure $work): mixed
    {
        return $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), $work);
    }
}
