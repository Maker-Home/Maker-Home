<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Console\Commands\OneOff\ReencryptSecretsCommand;
use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\OperatorFacts;
use App\Contracts\RandomSource;
use App\Contracts\Settings\ReencryptableStore;
use App\Enums\SettingType;
use App\Models\People\Person;
use App\Services\Audit\WorkingStore;
use App\Services\SecondFactor\AuthenticatorSecrets;
use App\Services\SecondFactor\SecondFactorService;
use App\Services\Settings\ProcessMasterKeys;
use App\Services\Settings\SettingSecrets;
use App\Services\Settings\SettingsStore;
use App\Services\Settings\StoredSettings;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use App\Support\SecondFactor\FactorSetUp;
use App\Support\SecondFactor\SecondFactorKeys;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\MasterKey;
use App\Support\SettingDeclaration;
use App\Support\SettingDeclarations;
use App\Support\Settings\EncryptedColumnCensus;
use App\Support\Settings\ReencryptableStores;
use App\Support\Settings\SettingValues;
use App\Support\Settings\SettingView;
use App\Support\Settings\StoredSecret;
use Database\Fixtures\PersonFixture;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;
use Psr\Clock\ClockInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\FixedOperatorFacts;
use Tests\Support\OneValueStore;
use Tests\Support\Settings\HeldByAnotherRunLock;
use Tests\Support\Settings\MemoryStore;
use Tests\Support\Settings\SystemAdminFor;
use Tests\TestCase;

/**
 * The one-off reencrypt-secrets (docs/design.md SEC-64, OPS-31): after the master key is replaced, every
 * value of every registered store made under the retired key is listed by a dry run and encrypted again
 * under the current one by a write run, through the audit path, for the system admin named; what a store
 * can only count is listed as not covered and fails the run, dry or not. It says which master keys the
 * process holds, refuses a process that runs on another version than the one given, and says a retired
 * key can leave only when it holds one and nothing is under it.
 */
final class ReencryptSecretsCommandTest extends TestCase
{
    /** Every file that encrypts under the keyring, with the store that encrypts what it keeps again; null for one that keeps nothing. */
    private const array ENCRYPTING = [
        'app/Services/Api/IdempotencyKeyStore.php' => 'Kept idempotent answers',
        'app/Services/Api/IdempotentAnswerSecrets.php' => 'Kept idempotent answers',
        'app/Services/Audit/AuditChainWriter.php' => 'Audit trail kept-apart values',
        'app/Services/Audit/AuditSensitiveValueSecrets.php' => 'Audit trail kept-apart values',
        'app/Services/Files/StoredFiles.php' => 'Stored file keys',
        'app/Services/Hooks/WebhookSubscriptions.php' => 'Outgoing webhook signing secrets',
        'app/Services/IncomingWebhooks/IncomingWebhookBodies.php' => 'Kept incoming calls',
        'app/Services/IncomingWebhooks/IncomingWebhookRows.php' => 'Kept incoming calls',
        'app/Services/Integrations/PluginSettingValues.php' => 'Plugin secrets',
        'app/Services/Integrations/PluginStores.php' => 'Plugin secrets',
        'app/Services/Payments/PaymentMethodTokens.php' => 'Saved payment method tokens',
        'app/Services/Payments/PaymentMethods.php' => 'Saved payment method tokens',
        'app/Services/SecondFactor/SecondFactorService.php' => 'Authenticator app secrets',
        'app/Services/Settings/SettingsStore.php' => 'Settings',
        'app/Services/SignIn/SigningKeys.php' => 'Token signing key pair',
        // A cursor is handed to the caller and kept by nobody.
        'app/Support/Api/CursorPager.php' => null,
    ];

    public function test_a_dry_run_lists_the_secrets_under_the_retired_key_and_a_write_run_encrypts_them_again(): void
    {
        $retired = MasterKey::fromText('7:'.bin2hex(random_bytes(MasterKey::BYTES)));
        $current = MasterKey::fromText('8:'.bin2hex(random_bytes(MasterKey::BYTES)));
        $random = $this->app->make(RandomSource::class);
        $setting = $this->declare();
        $this->useKeyring(new Keyring($retired, [], $random));
        $stored = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): SettingView|Refusal => DB::transaction(
            fn (): SettingView|Refusal => $this->app->make(SettingsStore::class)->set($setting, 'kept-'.$setting->name),
        ));
        $this->assertInstanceOf(SettingView::class, $stored);
        $this->assertStringStartsWith('{enc:7.1}', (string) DB::table('settings')->where('name', $setting->name)->value('encrypted_value'));
        $this->useKeyring(new Keyring($current, [$retired], $random));
        $this->onlyStores(['settings' => fn (): ReencryptableStore => $this->onlySetting($setting->name)]);
        $this->app->instance(OperatorFacts::class, new FixedOperatorFacts('server-host', 'operator'));
        $forPerson = SystemAdminFor::make($this->app);

        [$dryExit, $dryOutput] = $this->runCommand('mh:oneoff:reencrypt-secrets', ['masterVersion' => '8']);
        $this->assertStringStartsWith('{enc:7.1}', (string) DB::table('settings')->where('name', $setting->name)->value('encrypted_value'));
        [$exit, $output] = $this->runCommand('mh:oneoff:reencrypt-secrets', ['masterVersion' => '8', '--dry-run' => 'no', '--for' => $forPerson->public_id]);

        $this->assertSame(0, $dryExit, $dryOutput);
        $this->assertStringContainsString('Master key in use: version 8. Retired master keys held: version 7.', $dryOutput);
        $this->assertStringContainsString($setting->name, $dryOutput);
        $this->assertStringContainsString('{enc:7.1}', $dryOutput);
        $this->assertStringContainsString('Dry run: nothing was written.', $dryOutput);
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Encrypted again: 1.', $output);
        $row = DB::table('settings')->where('name', $setting->name)->first();
        $this->assertNotNull($row);
        $this->assertStringStartsWith('{enc:8.1}', (string) $row->encrypted_value);
        $reader = $this->app->make(StoredSettings::class);
        $reader->refresh();
        $this->assertSame('kept-'.$setting->name, $reader->text($setting->name));
        $entry = DB::table('audit_entries')->where('record_public_id', $row->public_id)->orderByDesc('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame('commandLine', $entry->actor_kind);
        $this->assertSame($forPerson->public_id, $entry->for_person_id);
        $this->assertStringContainsString('Retired master key version 7 can leave MH_ENCRYPTION_KEY_PREVIOUS once every server process has been made again', $output);
        [$againExit, $again] = $this->runCommand('mh:oneoff:reencrypt-secrets', ['masterVersion' => '8']);
        $this->assertSame(0, $againExit);
        $this->assertStringNotContainsString($setting->name, $again);
        $this->assertStringContainsString('Retired master key version 7 can leave', $again);
        $this->assertStringNotContainsString('can leave', $dryOutput, 'A dry run that found values under a retired key does not say the key can go.');
    }

    public function test_a_process_made_before_the_environment_changed_is_refused_and_says_no_key_can_leave(): void
    {
        $old = MasterKey::fromText('7:'.bin2hex(random_bytes(MasterKey::BYTES)));
        $this->useKeyring(new Keyring($old, [], $this->app->make(RandomSource::class)));
        $this->onlyStores([]);

        [$exit, $output] = $this->runCommand('mh:oneoff:reencrypt-secrets', ['masterVersion' => '8']);

        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('Master key in use: version 7. Retired master keys held: none.', $output);
        $this->assertStringContainsString('This process runs on master key version 7, not 8', $output);
        $this->assertStringContainsString('--force-recreate', $output);
        $this->assertStringNotContainsString('can leave', $output);
        $this->assertStringNotContainsString('Nothing the stores keep', $output);
    }

    public function test_a_process_that_holds_no_retired_key_never_says_one_can_leave(): void
    {
        $current = MasterKey::fromText('8:'.bin2hex(random_bytes(MasterKey::BYTES)));
        $this->useKeyring(new Keyring($current, [], $this->app->make(RandomSource::class)));
        $this->onlyStores([]);

        [$exit, $output] = $this->runCommand('mh:oneoff:reencrypt-secrets', ['masterVersion' => '8']);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Retired master keys held: none.', $output);
        $this->assertStringContainsString('This process holds no retired master key, so it can say nothing about one leaving the environment.', $output);
        $this->assertStringNotContainsString('can leave', $output);
    }

    public function test_a_value_no_held_key_decrypts_is_left_alone_while_every_value_after_it_is_encrypted_again_and_the_run_fails(): void
    {
        $lost = MasterKey::fromText('6:'.bin2hex(random_bytes(MasterKey::BYTES)));
        $retired = MasterKey::fromText('7:'.bin2hex(random_bytes(MasterKey::BYTES)));
        $current = MasterKey::fromText('8:'.bin2hex(random_bytes(MasterKey::BYTES)));
        $random = $this->app->make(RandomSource::class);
        $first = $this->declare();
        $second = $this->declare();
        $third = $this->declare();
        $this->useKeyring(new Keyring($retired, [], $random));
        $this->storeSetting($first, 'first');
        $this->useKeyring(new Keyring($lost, [], $random));
        $this->storeSetting($second, 'second');
        $this->useKeyring(new Keyring($retired, [], $random));
        $this->storeSetting($third, 'third');
        $this->useKeyring(new Keyring($current, [$retired], $random));
        $this->onlyStores([
            'first' => fn (): ReencryptableStore => $this->onlySetting($first->name),
            'second' => fn (): ReencryptableStore => $this->onlySetting($second->name),
            'third' => fn (): ReencryptableStore => $this->onlySetting($third->name),
        ]);
        $this->app->instance(OperatorFacts::class, new FixedOperatorFacts('server-host', 'operator'));
        $admin = SystemAdminFor::make($this->app);

        [$dryExit, $dry] = $this->runCommand('mh:oneoff:reencrypt-secrets', ['masterVersion' => '8']);
        [$exit, $output] = $this->runCommand('mh:oneoff:reencrypt-secrets', ['masterVersion' => '8', '--dry-run' => 'no', '--for' => $admin->public_id]);

        $this->assertSame(1, $dryExit, $dry);
        $this->assertStringContainsString('Under a master key this process does not hold: 1 values (1 under version 6)', $dry);
        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('Encrypted again: 2.', $output);
        $this->assertStringContainsString('Not read: 1 values do not decrypt with the keys this process holds.', $output);
        $this->assertStringContainsString($second->name, $output);
        $this->assertStringContainsString('master key version 6, which this process does not hold', $output);
        $this->assertStringNotContainsString('can leave', $output);
        $this->assertStringStartsWith('{enc:8.1}', (string) DB::table('settings')->where('name', $first->name)->value('encrypted_value'));
        $this->assertStringStartsWith('{enc:6.1}', (string) DB::table('settings')->where('name', $second->name)->value('encrypted_value'));
        $this->assertStringStartsWith('{enc:8.1}', (string) DB::table('settings')->where('name', $third->name)->value('encrypted_value'), 'The store after the value that does not decrypt is encrypted again.');
    }

    public function test_a_value_left_under_a_key_that_has_left_fails_the_dry_run_and_names_its_version(): void
    {
        $retired = MasterKey::fromText('7:'.bin2hex(random_bytes(MasterKey::BYTES)));
        $current = MasterKey::fromText('8:'.bin2hex(random_bytes(MasterKey::BYTES)));
        $random = $this->app->make(RandomSource::class);
        $setting = $this->declare();
        $this->useKeyring(new Keyring($retired, [], $random));
        $this->storeSetting($setting, 'written by a worker still on the old key after the last walk');
        $this->useKeyring(new Keyring($current, [], $random));
        $this->onlyStores(['settings' => fn (): ReencryptableStore => $this->onlySetting($setting->name)]);

        [$exit, $output] = $this->runCommand('mh:oneoff:reencrypt-secrets', ['masterVersion' => '8']);

        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('Under a master key this process does not hold: 1 values (1 under version 7)', $output);
        $this->assertStringContainsString('keep the sealed copy of the key', $output);
        $this->assertStringNotContainsString('Nothing the stores keep', $output);
    }

    public function test_a_worker_still_on_the_retired_key_fails_every_run_and_no_key_is_said_free_to_leave_until_it_is_made_again(): void
    {
        $retired = MasterKey::fromText('7:'.bin2hex(random_bytes(MasterKey::BYTES)));
        $current = MasterKey::fromText('8:'.bin2hex(random_bytes(MasterKey::BYTES)));
        $random = $this->app->make(RandomSource::class);
        $this->useKeyring(new Keyring($current, [$retired], $random));
        $this->onlyStores([]);
        $staleWorker = $this->processOn(new Keyring($retired, [], $random), 'worker-of-the-old-environment');
        $staleWorker->report('worker');

        [$dryExit, $dry] = $this->runCommand('mh:oneoff:reencrypt-secrets', ['masterVersion' => '8']);
        $staleWorker->stopped('worker');
        $this->processOn(new Keyring($current, [$retired], $random), 'worker-made-again')->report('worker');
        [$afterExit, $after] = $this->runCommand('mh:oneoff:reencrypt-secrets', ['masterVersion' => '8']);

        $this->assertSame(1, $dryExit, $dry);
        $this->assertStringContainsString('On another master key: 1 processes heard from lately.', $dry);
        $this->assertStringContainsString('worker-of-the-old-environment worker', $dry);
        $this->assertStringContainsString('version 7', $dry);
        $this->assertStringNotContainsString('can leave', $dry);
        $this->assertSame(0, $afterExit, $after);
        $this->assertStringContainsString('Retired master key version 7 can leave', $after);
        $this->processOn(new Keyring($current, [], $random), 'worker-made-again')->stopped('worker');
    }

    public function test_a_second_run_while_one_holds_the_lock_is_refused_and_does_nothing(): void
    {
        $this->useKeyring(new Keyring(MasterKey::fromText('8:'.bin2hex(random_bytes(MasterKey::BYTES))), [], $this->app->make(RandomSource::class)));
        $store = new MemoryStore(['first']);
        $this->app->instance(OperatorFacts::class, new FixedOperatorFacts('server-host', 'operator'));
        $admin = SystemAdminFor::make($this->app);
        $this->app->when(ReencryptSecretsCommand::class)->needs(NamedLock::class)->give(fn (): NamedLock => new HeldByAnotherRunLock($this->app->make(NamedLock::class), ReencryptSecretsCommand::RUN_LOCK));
        $this->onlyStores(['memory' => static fn (): ReencryptableStore => $store]);

        [$exit, $output] = $this->runCommand('mh:oneoff:reencrypt-secrets', ['masterVersion' => '8', '--dry-run' => 'no', '--for' => $admin->public_id]);

        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('Another run of this command is at work. Nothing was done', $output);
        $this->assertSame([], $store->order);
    }

    public function test_a_batch_takes_its_locks_in_the_order_of_their_names(): void
    {
        $this->useKeyring(new Keyring(MasterKey::fromText('8:'.bin2hex(random_bytes(MasterKey::BYTES))), [], $this->app->make(RandomSource::class)));
        $store = new MemoryStore(['a', 'b', 'c'], null, false, ['a' => 'lock.c', 'b' => 'lock.a', 'c' => 'lock.b']);
        $this->onlyStores(['memory' => static fn (): ReencryptableStore => $store]);
        $this->app->instance(OperatorFacts::class, new FixedOperatorFacts('server-host', 'operator'));
        $admin = SystemAdminFor::make($this->app);

        [$exit, $output] = $this->runCommand('mh:oneoff:reencrypt-secrets', ['masterVersion' => '8', '--dry-run' => 'no', '--for' => $admin->public_id]);

        $this->assertSame(0, $exit, $output);
        $this->assertSame(['b', 'c', 'a'], $store->order);
    }

    public function test_another_failure_stops_the_run_in_its_own_words_and_is_not_called_a_value_that_does_not_decrypt(): void
    {
        $this->useKeyring(new Keyring(MasterKey::fromText('8:'.bin2hex(random_bytes(MasterKey::BYTES))), [], $this->app->make(RandomSource::class)));
        $store = new MemoryStore(['first'], new \RuntimeException('The kept-apart values of a record are being removed for longer than the wait.'));
        $this->onlyStores(['memory' => static fn (): ReencryptableStore => $store]);
        $this->app->instance(OperatorFacts::class, new FixedOperatorFacts('server-host', 'operator'));
        $admin = SystemAdminFor::make($this->app);

        [$exit, $output] = $this->runCommand('mh:oneoff:reencrypt-secrets', ['masterVersion' => '8', '--dry-run' => 'no', '--for' => $admin->public_id]);

        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('The kept-apart values of a record are being removed for longer', $output);
        $this->assertStringNotContainsString('does not decrypt', $output);
        $this->assertStringNotContainsString('Nothing the stores keep', $output);
    }

    public function test_a_write_run_commits_a_batch_at_a_time_and_says_a_key_can_leave_only_when_the_stores_read_again_hold_nothing_under_it(): void
    {
        $this->useKeyring(new Keyring(MasterKey::fromText('8:'.bin2hex(random_bytes(MasterKey::BYTES))), [MasterKey::fromText('7:'.bin2hex(random_bytes(MasterKey::BYTES)))], $this->app->make(RandomSource::class)));
        $ids = array_map(static fn (int $index): string => sprintf('value%04d', $index), range(1, ReencryptSecretsCommand::BATCH * 2 + 1));
        $store = new MemoryStore($ids);
        $stuck = new MemoryStore(['stuck'], null, true);
        $this->app->instance(OperatorFacts::class, new FixedOperatorFacts('server-host', 'operator'));
        $admin = SystemAdminFor::make($this->app);

        $this->onlyStores(['memory' => static fn (): ReencryptableStore => $store]);
        [$dryExit, $dry] = $this->runCommand('mh:oneoff:reencrypt-secrets', ['masterVersion' => '8']);
        [$exit, $output] = $this->runCommand('mh:oneoff:reencrypt-secrets', ['masterVersion' => '8', '--dry-run' => 'no', '--for' => $admin->public_id]);
        $this->onlyStores(['stuck' => static fn (): ReencryptableStore => $stuck]);
        [$stuckExit, $stuckOutput] = $this->runCommand('mh:oneoff:reencrypt-secrets', ['masterVersion' => '8', '--dry-run' => 'no', '--for' => $admin->public_id]);

        $this->assertSame(0, $dryExit, $dry);
        $this->assertStringContainsString('Under an old key: '.count($ids).' values, too many to name one by one.', $dry);
        $this->assertStringContainsString('Memory', $dry);
        $this->assertStringContainsString((string) count($ids), $dry);
        $this->assertStringNotContainsString('value0001', $dry, 'Past the list, values are counted and not named.');
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Encrypted again: '.count($ids).'.', $output);
        $this->assertCount(3, array_unique($store->transactions), 'One transaction a batch.');
        $this->assertStringContainsString('Retired master key version 7 can leave', $output);
        $this->assertSame(1, $stuckExit, $stuckOutput);
        $this->assertStringContainsString('Encrypted again: 1.', $stuckOutput);
        $this->assertStringContainsString('Still under an old key when the stores were read again: 1 values.', $stuckOutput);
        $this->assertStringNotContainsString('can leave', $stuckOutput);
    }

    public function test_a_write_is_refused_for_a_person_not_on_file_and_for_one_who_is_no_system_admin(): void
    {
        $this->onlyStores([]);
        $nobody = $this->app->make(PublicIdGenerator::class)->next();
        $member = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): Person => $this->app->make(PersonFixture::class)->person());
        $current = $this->app->make(Keyring::class)->currentMasterVersion();

        [$unknownExit, $unknown] = $this->runCommand('mh:oneoff:reencrypt-secrets', ['masterVersion' => (string) $current, '--dry-run' => 'no', '--for' => $nobody->value]);
        [$memberExit, $notAdmin] = $this->runCommand('mh:oneoff:reencrypt-secrets', ['masterVersion' => (string) $current, '--dry-run' => 'no', '--for' => $member->public_id]);

        $this->assertSame(1, $unknownExit);
        $this->assertStringContainsString('--for: no person on file has the id '.$nobody->value, $unknown);
        $this->assertStringNotContainsString('Master key in use', $unknown);
        $this->assertSame(1, $memberExit);
        $this->assertStringContainsString('--for: the person named holds no role with the global admin permission', $notAdmin);
        $this->assertStringNotContainsString('Master key in use', $notAdmin);
    }

    public function test_an_authenticator_apps_secret_under_the_retired_key_is_encrypted_again_and_still_checks_codes(): void
    {
        $retired = MasterKey::fromText('7:'.bin2hex(random_bytes(MasterKey::BYTES)));
        $current = MasterKey::fromText('8:'.bin2hex(random_bytes(MasterKey::BYTES)));
        $random = $this->app->make(RandomSource::class);
        $this->useKeyring(new Keyring($retired, [], $random));
        [$authenticatorId, $secret] = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), function (): array {
            $person = $this->app->make(PersonFixture::class)->person();
            $factors = $this->app->make(SecondFactorService::class);
            $secret = $factors->newAuthenticator($person)->secret;
            $setUp = $factors->setUpAuthenticator($person, 'Phone', $secret, (new Google2FA)->getCurrentOtp($secret));
            $this->assertInstanceOf(FactorSetUp::class, $setUp);

            return [(string) $factors->authenticatorsOf($person)[0]->public_id, $secret];
        });
        $this->assertStringStartsWith('{enc:7.1}', $this->authenticatorSecret($authenticatorId));
        $this->useKeyring(new Keyring($current, [$retired], $random));
        $this->onlyStores(['authenticatorSecrets' => fn (): ReencryptableStore => new OneValueStore($this->app->make(AuthenticatorSecrets::class), [$authenticatorId])]);
        $this->app->instance(OperatorFacts::class, new FixedOperatorFacts('server-host', 'operator'));
        $admin = SystemAdminFor::make($this->app);

        [$dryExit, $dry] = $this->runCommand('mh:oneoff:reencrypt-secrets', ['masterVersion' => '8']);
        [$exit, $output] = $this->runCommand('mh:oneoff:reencrypt-secrets', ['masterVersion' => '8', '--dry-run' => 'no', '--for' => $admin->public_id]);

        $this->assertSame(0, $dryExit, $dry);
        $this->assertStringContainsString('Authenticator app secrets', $dry);
        $this->assertStringContainsString($authenticatorId, $dry);
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Encrypted again: 1.', $output);
        $this->assertStringStartsWith('{enc:8.1}', $this->authenticatorSecret($authenticatorId));
        $this->assertSame($secret, (new Keyring($current, [], $random))->decrypt(SecondFactorKeys::authenticatorSecrets(), $this->authenticatorSecret($authenticatorId)), 'The app keeps its secret, read with the retired key gone.');
    }

    public function test_values_a_store_cannot_encrypt_again_are_listed_and_fail_every_run_while_the_rest_are_encrypted_again(): void
    {
        $retired = MasterKey::fromText('7:'.bin2hex(random_bytes(MasterKey::BYTES)));
        $current = MasterKey::fromText('8:'.bin2hex(random_bytes(MasterKey::BYTES)));
        $random = $this->app->make(RandomSource::class);
        $covered = $this->declare();
        $counted = $this->declare();
        $this->useKeyring(new Keyring($retired, [], $random));
        $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): bool => DB::transaction(function () use ($covered, $counted): bool {
            $this->app->make(SettingsStore::class)->set($covered, 'covered');
            $this->app->make(SettingsStore::class)->set($counted, 'counted');

            return true;
        }));
        $this->useKeyring(new Keyring($current, [$retired], $random));
        $census = new EncryptedColumnCensus('Sample column', 'settings', 'name', 'encrypted_value', SettingValues::purpose(), $this->app->make(Keyring::class), $this->app->make(ConnectionResolverInterface::class));
        $this->onlyStores([
            'settings' => fn (): ReencryptableStore => $this->onlySetting($covered->name),
            'sample' => fn (): ReencryptableStore => $this->only($census, $counted->name),
        ]);
        $this->app->instance(OperatorFacts::class, new FixedOperatorFacts('server-host', 'operator'));
        $forPerson = SystemAdminFor::make($this->app);

        [$dryExit, $dryOutput] = $this->runCommand('mh:oneoff:reencrypt-secrets', ['masterVersion' => '8']);
        [$exit, $output] = $this->runCommand('mh:oneoff:reencrypt-secrets', ['masterVersion' => '8', '--dry-run' => 'no', '--for' => $forPerson->public_id]);

        $this->assertSame(1, $dryExit);
        $this->assertStringContainsString('Not covered: 1 values', $dryOutput);
        $this->assertStringContainsString('Sample column', $dryOutput);
        $this->assertStringContainsString($counted->name, $dryOutput);
        $this->assertStringContainsString('Keep the retired key', $dryOutput);
        $this->assertStringNotContainsString('can leave', $output);
        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('Encrypted again: 1.', $output);
        $this->assertStringContainsString($counted->name, $output);
        $this->assertStringStartsWith('{enc:8.1}', (string) DB::table('settings')->where('name', $covered->name)->value('encrypted_value'));
        $this->assertStringStartsWith('{enc:7.1}', (string) DB::table('settings')->where('name', $counted->name)->value('encrypted_value'));
    }

    public function test_every_store_of_values_under_the_master_key_is_registered_and_encrypts_them_again(): void
    {
        $stores = $this->app->make(ReencryptableStores::class)->all();
        $names = array_map(static fn (ReencryptableStore $store): string => $store->name(), $stores);
        $counted = array_map(static fn (ReencryptableStore $store): string => $store->name(), array_values(array_filter($stores, static fn (ReencryptableStore $store): bool => ! $store->canReencrypt())));

        $this->assertSame([
            'Settings',
            'Token signing key pair',
            'Kept idempotent answers',
            'Audit trail kept-apart values',
            'Stored file keys',
            'Outgoing webhook signing secrets',
            'Kept incoming calls',
            'Plugin secrets',
            'Saved payment method tokens',
            'Authenticator app secrets',
        ], $names);
        $this->assertSame([], $counted, 'A store that only counts keeps the retired key in the environment for good.');
    }

    public function test_every_value_the_keyring_encrypts_and_keeps_is_reached_by_a_registered_store(): void
    {
        $registered = array_map(static fn (ReencryptableStore $store): string => $store->name(), $this->app->make(ReencryptableStores::class)->all());
        $found = [];
        foreach ([base_path('app'), base_path('plugins')] as $root) {
            if (! is_dir($root)) {
                continue;
            }
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file instanceof \SplFileInfo && $file->getExtension() === 'php' && preg_match('/->encrypt\(/', (string) file_get_contents($file->getPathname())) === 1) {
                    $found[] = substr($file->getPathname(), strlen(base_path()) + 1);
                }
            }
        }
        sort($found);

        $this->assertSame(array_keys(self::ENCRYPTING), $found, 'A class that encrypts under the keyring is named in ENCRYPTING with the store that encrypts its values again, or with null when it keeps nothing.');
        foreach (self::ENCRYPTING as $file => $store) {
            if ($store !== null) {
                $this->assertContains($store, $registered, "{$file} keeps values that no registered store encrypts again.");
            }
        }
    }

    public function test_a_write_run_that_names_nobody_writes_nothing(): void
    {
        [$exit, $output] = $this->runCommand('mh:oneoff:reencrypt-secrets', ['masterVersion' => '8', '--dry-run' => 'no']);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('--for', $output);
    }

    /**
     * The master key a process on another machine says it encrypts under, as a worker or the scheduler
     * says it.
     *
     * @param  Keyring  $keyring  That process's keyring.
     * @param  string  $machine  Its machine's name.
     */
    private function processOn(Keyring $keyring, string $machine): ProcessMasterKeys
    {
        return new ProcessMasterKeys($this->app->make(WorkingStore::class), $keyring, $this->app->make(ClockInterface::class), $machine, ProcessMasterKeysTest::HEARD_WITHIN_SECONDS);
    }

    /**
     * Declare a secret setting under a name of this test's own.
     */
    private function declare(): SettingDeclaration
    {
        $declaration = new SettingDeclaration('sample'.$this->app->make(PublicIdGenerator::class)->next()->value, SettingType::Text, '', true);
        $this->app->make(SettingDeclarations::class)->declare($declaration);

        return $declaration;
    }

    /**
     * Store a secret setting's value as a person acting.
     *
     * @param  SettingDeclaration  $setting  The setting.
     * @param  string  $value  Its value.
     */
    private function storeSetting(SettingDeclaration $setting, string $value): void
    {
        $stored = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): SettingView|Refusal => DB::transaction(
            fn (): SettingView|Refusal => $this->app->make(SettingsStore::class)->set($setting, $value),
        ));
        $this->assertInstanceOf(SettingView::class, $stored);
    }

    /**
     * An authenticator app's secret as its table holds it.
     *
     * @param  string  $authenticatorId  The authenticator's public id.
     */
    private function authenticatorSecret(string $authenticatorId): string
    {
        return (string) DB::table('authenticators')->where('public_id', $authenticatorId)->value('encrypted_secret');
    }

    /**
     * Run the command over these stores alone, so what other tests left encrypted under their own keys is
     * not in this one's way.
     *
     * @param  array<string, \Closure(): ReencryptableStore>  $makers  The stores, by key.
     */
    private function onlyStores(array $makers): void
    {
        $stores = new ReencryptableStores;
        foreach ($makers as $key => $maker) {
            $stores->add($key, $maker);
        }
        $this->app->instance(ReencryptableStores::class, $stores);
        /** @var ConsoleKernel $console The application's own kernel, which the contract names. */
        $console = $this->app->make(Kernel::class);
        $console->setArtisan(null);
    }

    /**
     * The settings' own store, narrowed to one setting.
     *
     * @param  string  $name  The setting.
     */
    private function onlySetting(string $name): ReencryptableStore
    {
        return $this->only($this->app->make(SettingSecrets::class), $name);
    }

    /**
     * A store narrowed to one value.
     *
     * @param  ReencryptableStore  $store  The store.
     * @param  string  $id  The value it names.
     */
    private function only(ReencryptableStore $store, string $id): ReencryptableStore
    {
        return new readonly class($store, $id) implements ReencryptableStore
        {
            /**
             * @param  ReencryptableStore  $store  The store.
             * @param  string  $id  The value kept.
             */
            public function __construct(private ReencryptableStore $store, private string $id) {}

            /**
             * The store's name.
             */
            #[\Override]
            public function name(): string
            {
                return $this->store->name();
            }

            /**
             * The one value, when it is under an old key.
             *
             * @return \Generator<int, StoredSecret>
             */
            #[\Override]
            public function underOldKeys(): \Generator
            {
                foreach ($this->store->underOldKeys() as $secret) {
                    if ($secret->id === $this->id) {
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
                return $this->store->canReencrypt();
            }

            /**
             * As the store.
             *
             * @param  StoredSecret  $secret  The value.
             */
            #[\Override]
            public function reencrypt(StoredSecret $secret): bool
            {
                return $this->store->reencrypt($secret);
            }
        };
    }

    /**
     * Run on a keyring of the test's own from here on: everything that holds the keyring is made again,
     * the commands among them.
     *
     * @param  Keyring  $keyring  The keyring.
     */
    private function useKeyring(Keyring $keyring): void
    {
        $this->app->instance(Keyring::class, $keyring);
        $this->app->forgetInstance(SettingsStore::class);
        $this->app->forgetInstance(StoredSettings::class);
        $this->app->forgetInstance(SecondFactorService::class);
        /** @var ConsoleKernel $console The application's own kernel, which the contract names. */
        $console = $this->app->make(Kernel::class);
        $console->setArtisan(null);
    }
}
