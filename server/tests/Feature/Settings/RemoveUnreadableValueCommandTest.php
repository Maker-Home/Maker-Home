<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Console\Commands\OneOff\RemoveUnreadableValueCommand;
use App\Contracts\ActorContext;
use App\Contracts\OperatorDetails;
use App\Contracts\RandomSource;
use App\Contracts\SettingsReader;
use App\Enums\WorkingTable;
use App\Models\People\Person;
use App\Services\Api\IdempotencyKeyStore;
use App\Services\Api\ResponseAuthorizationsColumn;
use App\Services\Audit\WorkingStore;
use App\Support\Api\IdempotencyClaim;
use App\Support\PublicIdGenerator;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\MasterKey;
use Database\Fixtures\PersonFixture;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Audit\AuditedThing;
use Tests\Support\Audit\AuditTestTables;
use Tests\Support\Audit\Things;
use Tests\Support\FakeActorContext;
use Tests\Support\FixedOperatorDetails;
use Tests\Support\MemoryLogger;
use Tests\Support\Settings\SystemAdminFor;
use Tests\TestCase;

/**
 * The one-off remove-unreadable-value (docs/design.md SEC-64): a value the audit trail keeps apart, or a
 * kept idempotent answer, that no key this process holds decrypts is removed for a system admin, the
 * first through the audit path with an entry naming its field, the second with a line in the log; a value
 * under a master key this process does not hold is refused, naming the version to put back, unless that
 * version is said to be lost; the confirm shows why the value does not read, its record and its field; a
 * value that decrypts, and an id that names nothing, are refused; a dry run removes nothing.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class RemoveUnreadableValueCommandTest extends TestCase
{
    #[Group('slow')]
    public function test_a_kept_apart_value_whose_key_is_lost_is_removed_with_an_entry_once_the_operator_says_so_and_one_that_decrypts_is_refused(): void
    {
        AuditTestTables::ensure();
        $thing = $this->acting(static fn (): AuditedThing => DB::transaction(static fn (): AuditedThing => Things::create(['name' => 'lost key', 'contact_email' => 'lost-key@example.org'])));
        $valueId = (string) DB::table('audit_sensitive_values')->where('record_public_id', $thing->public_id)->value('public_id');
        $made = $this->app->make(Keyring::class);
        $madeVersion = $made->currentMasterVersion();
        $next = MasterKey::fromText(($madeVersion + 1).':'.bin2hex(random_bytes(MasterKey::BYTES)));
        $this->swap(OperatorDetails::class, new FixedOperatorDetails('server-host', 'operator'));
        $admin = SystemAdminFor::make($this->app);
        $retiredText = config('app.keyring.master_key');
        $this->assertIsString($retiredText);

        $this->useKeyring(new Keyring($next, [MasterKey::fromText($retiredText)], $this->app->make(RandomSource::class)));
        [$refusedExit, $refused] = $this->runCommand('mh:oneoff:remove-unreadable-value', ['store' => 'keptApartValue', 'valueId' => $valueId, '--dry-run' => 'no', '--for' => $admin->public_id]);
        $this->useKeyring(new Keyring($next, [], $this->app->make(RandomSource::class)));
        [$notHeldExit, $notHeld] = $this->runCommand('mh:oneoff:remove-unreadable-value', ['store' => 'keptApartValue', 'valueId' => $valueId, '--dry-run' => 'no', '--for' => $admin->public_id]);
        [$wrongVersionExit, $wrongVersion] = $this->runCommand('mh:oneoff:remove-unreadable-value', ['store' => 'keptApartValue', 'valueId' => $valueId, '--key-lost' => (string) ($madeVersion + 5), '--dry-run' => 'no', '--for' => $admin->public_id]);
        [$dryExit, $dry] = $this->runCommand('mh:oneoff:remove-unreadable-value', ['store' => 'keptApartValue', 'valueId' => $valueId, '--key-lost' => (string) $madeVersion]);
        $keptByRefusalsAndDryRun = DB::table('audit_sensitive_values')->where('public_id', $valueId)->count();
        [$exit, $output] = $this->runCommand('mh:oneoff:remove-unreadable-value', ['store' => 'keptApartValue', 'valueId' => $valueId, '--key-lost' => (string) $madeVersion, '--dry-run' => 'no', '--for' => $admin->public_id]);
        [$noneExit, $none] = $this->runCommand('mh:oneoff:remove-unreadable-value', ['store' => 'keptApartValue', 'valueId' => $valueId, '--dry-run' => 'no', '--for' => $admin->public_id]);
        $this->useKeyring($made);

        $this->assertSame(1, $refusedExit);
        $this->assertStringContainsString('decrypts with the keys this process holds', $refused);
        $this->assertSame(1, $notHeldExit, $notHeld);
        $this->assertStringContainsString("is under master key version {$madeVersion}, which this process does not hold", $notHeld);
        $this->assertStringContainsString('put it in MH_ENCRYPTION_KEY_PREVIOUS', $notHeld);
        $this->assertStringContainsString("--key-lost={$madeVersion}", $notHeld);
        $this->assertSame(1, $wrongVersionExit, $wrongVersion);
        $this->assertStringContainsString("is under master key version {$madeVersion}", $wrongVersion);
        $this->assertSame(0, $dryExit, $dry);
        $this->assertStringContainsString('Dry run: nothing was written.', $dry);
        $this->assertStringContainsString('auditedThing '.$thing->public_id, $dry, 'The confirm names the record the value belongs to.');
        $this->assertStringContainsString('contactEmail', $dry, 'And its field.');
        $this->assertStringContainsString("master key version {$madeVersion}, which this process does not hold", $dry, 'And why it does not read.');
        $this->assertSame(1, $keptByRefusalsAndDryRun);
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

    #[Group('slow')]
    public function test_a_kept_answer_whose_key_is_lost_is_removed_its_key_freed_and_its_removal_logged_for_the_person_named(): void
    {
        $claim = new IdempotencyClaim($this->app->make(PublicIdGenerator::class)->next()->value, 'sampleOperation', 'key-'.bin2hex(random_bytes(6)), 'fingerprint');
        $made = $this->app->make(Keyring::class);
        $lostVersion = $made->currentMasterVersion() + 1;
        $lost = new Keyring(MasterKey::fromText($lostVersion.':'.bin2hex(random_bytes(MasterKey::BYTES))), [], $this->app->make(RandomSource::class));
        DB::transaction(function () use ($lost, $claim): void {
            $this->keeper($lost)->keep($claim, new Response('{"secret":"shown once"}', 201));
        });
        $row = (string) DB::table(WorkingTable::IdempotencyKeys->value)->where('key', $claim->key)->value('id');
        $this->swap(OperatorDetails::class, new FixedOperatorDetails('server-host', 'operator'));
        $admin = SystemAdminFor::make($this->app);
        $log = new MemoryLogger;
        $this->app->when(RemoveUnreadableValueCommand::class)->needs(LoggerInterface::class)->give(static fn (): LoggerInterface => $log);
        $this->useKeyring($made);

        [$refusedExit, $refused] = $this->runCommand('mh:oneoff:remove-unreadable-value', ['store' => 'storedResponse', 'valueId' => $row, '--dry-run' => 'no', '--for' => $admin->public_id]);
        [$exit, $output] = $this->runCommand('mh:oneoff:remove-unreadable-value', ['store' => 'storedResponse', 'valueId' => $row, '--key-lost' => (string) $lostVersion, '--dry-run' => 'no', '--for' => $admin->public_id]);
        [$unknownExit, $unknown] = $this->runCommand('mh:oneoff:remove-unreadable-value', ['store' => 'settings', 'valueId' => $row, '--dry-run' => 'no', '--for' => $admin->public_id]);

        $this->assertSame(1, $refusedExit, $refused);
        $this->assertStringContainsString("--key-lost={$lostVersion}", $refused);
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('sampleOperation', $output, 'The confirm names the operation the answer answered.');
        $this->assertSame(0, DB::table(WorkingTable::IdempotencyKeys->value)->where('key', $claim->key)->count());
        $this->assertTrue($log->has('info', 'A kept answer no key decrypts was removed'));
        $this->assertSame(['storedResponse' => $row, 'operationId' => 'sampleOperation', 'forPersonId' => $admin->public_id], ApiTestCase::withoutTags($log->entries()[0]['context']));
        $this->assertSame(1, $unknownExit);
        $this->assertStringContainsString('The store is keptApartValue or storedResponse', $unknown);
    }

    public function test_a_removal_is_refused_for_a_person_who_is_no_system_admin(): void
    {
        $member = $this->acting(fn (): Person => $this->app->make(PersonFixture::class)->person());

        [$exit, $output] = $this->runCommand('mh:oneoff:remove-unreadable-value', ['store' => 'storedResponse', 'valueId' => '1', '--key-lost' => '9', '--dry-run' => 'no', '--for' => $member->public_id]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('--for: the person named holds no role with the global admin permission', $output);
    }

    /**
     * Run on a keyring from here on, the commands made again.
     *
     * @param  Keyring  $keyring  The keyring.
     */
    private function useKeyring(Keyring $keyring): void
    {
        $this->swap(Keyring::class, $keyring);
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
        return new IdempotencyKeyStore($this->app->make(WorkingStore::class), $keyring, $this->app->make(ClockInterface::class), $this->app->make(SettingsReader::class), $this->app->make(ResponseAuthorizationsColumn::class));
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
