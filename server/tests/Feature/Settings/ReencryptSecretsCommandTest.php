<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Contracts\ActorContext;
use App\Contracts\OperatorFacts;
use App\Contracts\RandomSource;
use App\Contracts\Settings\ReencryptableStore;
use App\Enums\SettingType;
use App\Services\Settings\SettingSecrets;
use App\Services\Settings\SettingsStore;
use App\Services\Settings\StoredSettings;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\MasterKey;
use App\Support\SettingDeclaration;
use App\Support\SettingDeclarations;
use App\Support\Settings\EncryptedColumnCensus;
use App\Support\Settings\ReencryptableStores;
use App\Support\Settings\SettingValues;
use App\Support\Settings\SettingView;
use App\Support\Settings\StoredSecret;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\Support\FixedOperatorFacts;
use Tests\TestCase;

/**
 * The one-off reencrypt-secrets (docs/design.md SEC-64, OPS-31): after the master key is replaced, every
 * value of every registered store made under the retired key is listed by a dry run and encrypted again
 * under the current one by a write run, through the audit path, for the person named; what a store can
 * only count is listed as not covered and fails the run, dry or not.
 */
final class ReencryptSecretsCommandTest extends TestCase
{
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
        $forPerson = $this->app->make(PublicIdGenerator::class)->next();

        [$dryExit, $dryOutput] = $this->runCommand('mh:oneoff:reencrypt-secrets');
        $this->assertStringStartsWith('{enc:7.1}', (string) DB::table('settings')->where('name', $setting->name)->value('encrypted_value'));
        [$exit, $output] = $this->runCommand('mh:oneoff:reencrypt-secrets', ['--dry-run' => 'no', '--for' => $forPerson->value]);

        $this->assertSame(0, $dryExit, $dryOutput);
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
        $this->assertSame($forPerson->value, $entry->for_person_id);
        $this->assertStringContainsString('Nothing the stores keep is under a retired key now', $output);
        [$againExit, $again] = $this->runCommand('mh:oneoff:reencrypt-secrets');
        $this->assertSame(0, $againExit);
        $this->assertStringNotContainsString($setting->name, $again);
        $this->assertStringContainsString('Nothing the stores keep is under a retired key now', $again);
        $this->assertStringNotContainsString('Nothing the stores keep is under a retired key now', $dryOutput, 'A dry run that found values under a retired key does not say the key can go.');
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
        $forPerson = $this->app->make(PublicIdGenerator::class)->next();

        [$dryExit, $dryOutput] = $this->runCommand('mh:oneoff:reencrypt-secrets');
        [$exit, $output] = $this->runCommand('mh:oneoff:reencrypt-secrets', ['--dry-run' => 'no', '--for' => $forPerson->value]);

        $this->assertSame(1, $dryExit);
        $this->assertStringContainsString('Not covered: 1 values', $dryOutput);
        $this->assertStringContainsString('Sample column', $dryOutput);
        $this->assertStringContainsString($counted->name, $dryOutput);
        $this->assertStringContainsString('Keep the retired key', $dryOutput);
        $this->assertStringNotContainsString('under a retired key now', $output);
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

        $this->assertSame('Settings', $names[0] ?? null);
        $this->assertSame([], $counted, 'A store that only counts keeps the retired key in the environment for good.');
        foreach (['Audit trail kept-apart values', 'Kept idempotent answers'] as $expected) {
            $this->assertContains($expected, $names);
        }
    }

    public function test_a_write_run_that_names_nobody_writes_nothing(): void
    {
        [$exit, $output] = $this->runCommand('mh:oneoff:reencrypt-secrets', ['--dry-run' => 'no']);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('--for', $output);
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
             * @return list<StoredSecret>
             */
            #[\Override]
            public function underOldKeys(): array
            {
                return array_values(array_filter($this->store->underOldKeys(), fn (StoredSecret $secret): bool => $secret->id === $this->id));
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
        /** @var ConsoleKernel $console The application's own kernel, which the contract names. */
        $console = $this->app->make(Kernel::class);
        $console->setArtisan(null);
    }
}
