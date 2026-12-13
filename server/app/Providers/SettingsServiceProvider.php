<?php

declare(strict_types=1);

namespace App\Providers;

use App\Console\Commands\OneOff\ReencryptSecretsCommand;
use App\Console\Commands\OneOff\RemoveUnreadableValueCommand;
use App\Console\Commands\Scheduling\RunScheduledJobCommand;
use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\SettingsReader;
use App\Models\Settings\Setting;
use App\Services\Api\IdempotentResponseSecrets;
use App\Services\Audit\AuditRecordNames;
use App\Services\Audit\AuditSensitiveValueSecrets;
use App\Services\Audit\WorkingStore;
use App\Services\Settings\KeyReplacementAdmins;
use App\Services\Settings\ProcessMasterKeys;
use App\Services\Settings\SettingPathResolver;
use App\Services\Settings\SettingRecordResource;
use App\Services\Settings\SettingSecrets;
use App\Services\Settings\SettingsStore;
use App\Services\Settings\StoredSettings;
use App\Support\Api\PathRecords;
use App\Support\Contract\PathParameterSchemas;
use App\Support\Secrets\Keyring;
use App\Support\Settings\AnyValue;
use App\Support\Settings\ReencryptableStores;
use App\Support\Settings\SettingChecks;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Psr\Clock\ClockInterface;

/**
 * The settings part (docs/design.md OPS-9, OPS-16, SEC-4, SEC-64): the stored settings and the one
 * reader of them, which takes the place of the ground's reader of declared defaults, the store every
 * write goes through, the checks the parts add to their settings, the list of stores of values kept
 * under the master key that `mh oneoff reencrypt-secrets` walks, with the settings' own first (every
 * other part adds its own once the parts have booted), the master key each worker and scheduler says it
 * encrypts under, for that one-off ({@see ProcessMasterKeys}), and `settingKey` in a path.
 *
 * Each part still declares its own settings in its own service provider; this part declares none.
 */
final class SettingsServiceProvider extends ServiceProvider
{
    /** What a setting's key is, as the contract writes the path parameter. */
    private const string KEY_PATTERN = '^[a-z][A-Za-z0-9]*(\.[a-z][A-Za-z0-9]*)*$';

    /** The longest key. */
    private const int KEY_MAX_LENGTH = 80;

    /** The commands whose process is the scheduler's: its tick, and the process that runs a scheduled row. */
    private const array SCHEDULER_COMMANDS = ['schedule:run', RunScheduledJobCommand::NAME];

    /**
     * Bind the reader in place of the declared defaults, unless something bound one before the service providers
     * registered, and the part's services.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(StoredSettings::class);
        $this->app->singletonIf(SettingsReader::class, static fn (Application $app): StoredSettings => $app->make(StoredSettings::class));
        $this->app->singleton(SettingChecks::class);
        $this->app->singleton(ReencryptableStores::class);
        // Made at its first use, not when artisan lists its commands: the one-off that re-encrypts takes it,
        // and a machine with no master key yet must still list them and generate one.
        $this->app->singleton(SettingsStore::class, static fn (Application $app): SettingsStore => (new \ReflectionClass(SettingsStore::class))
            ->newLazyGhost(static function (SettingsStore $store) use ($app): void {
                $app->call([$store, '__construct']);
            }));
        // The one-off says which master keys this process holds; its keyring is made at its first use for the same reason.
        $this->app->when(ReencryptSecretsCommand::class)->needs(Keyring::class)->give(static fn (Application $app): Keyring => (new \ReflectionClass(Keyring::class))
            ->newLazyProxy(static fn (): Keyring => $app->make(Keyring::class)));
        // So is the stores' of the one-off that removes a value no key decrypts.
        $this->app->when(RemoveUnreadableValueCommand::class)->needs(AuditSensitiveValueSecrets::class)->give(static fn (Application $app): AuditSensitiveValueSecrets => (new \ReflectionClass(AuditSensitiveValueSecrets::class))
            ->newLazyProxy(static fn (): AuditSensitiveValueSecrets => $app->make(AuditSensitiveValueSecrets::class)));
        $this->app->when(RemoveUnreadableValueCommand::class)->needs(IdempotentResponseSecrets::class)->give(static fn (Application $app): IdempotentResponseSecrets => (new \ReflectionClass(IdempotentResponseSecrets::class))
            ->newLazyProxy(static fn (): IdempotentResponseSecrets => $app->make(IdempotentResponseSecrets::class)));
        // Counted as running for as long as its own queue connection could still hand its job on.
        $handOn = [];
        $connections = config('queue.connections');
        foreach (is_array($connections) ? $connections : [] as $name => $connection) {
            if (is_array($connection) && is_int($connection['retry_after'] ?? null)) {
                $handOn[(string) $name] = $connection['retry_after'];
            }
        }
        $default = config('queue.default');
        $this->app->singleton(ProcessMasterKeys::class, static fn (Application $app): ProcessMasterKeys => (new \ReflectionClass(ProcessMasterKeys::class))
            ->newLazyGhost(static function (ProcessMasterKeys $keys) use ($app, $handOn, $default): void {
                $keys->__construct(
                    $app->make(WorkingStore::class),
                    $app->make(Keyring::class),
                    $app->make(ClockInterface::class),
                    (string) gethostname(),
                    $handOn,
                    is_string($default) ? $default : 'database',
                    ! $app->runningUnitTests(),
                );
            }));
        $this->app->singleton(AnyValue::class);
        $this->app->singleton(KeyReplacementAdmins::class);
        $this->app->singleton(SettingPathResolver::class);
        $this->app->singleton(SettingSecrets::class);
        $this->app->singleton(SettingRecordResource::class);
    }

    /**
     * Say which master key this process holds. Null, since an answer to the worker's turn of its loop that
     * is not null would stop it.
     *
     * @param  string  $type  What the process is.
     * @param  ?string  $connection  The queue connection a worker drains; null for the scheduler.
     */
    private function reported(string $type, ?string $connection = null): null
    {
        $this->app->make(ProcessMasterKeys::class)->report($type, $connection);

        return null;
    }

    /**
     * Register the settings' re-encryptable store, hear from each worker and scheduler which master key
     * it holds, resolve `settingKey` in a path, say what it holds, and register the setting's answer a write's
     * If-Match is compared with.
     */
    public function boot(): void
    {
        $this->app->make(AuditRecordNames::class)->add(Setting::class);
        $this->app->make(ReencryptableStores::class)->add('settings', fn (): SettingSecrets => $this->app->make(SettingSecrets::class));
        Event::listen(Looping::class, fn (Looping $looping): null => $this->reported('worker', $looping->connectionName));
        Event::listen(CommandStarting::class, function (CommandStarting $starting): void {
            if (in_array($starting->command, self::SCHEDULER_COMMANDS, true)) {
                $this->reported('scheduler');
            }
        });

        $paths = $this->app->make(PathRecords::class);
        $paths->register('settingKey', fn (): PathRecordResolver => $this->app->make(SettingPathResolver::class));
        $paths->registerResource(SettingRecordResource::PARAMETER, fn (): PathRecordResource => $this->app->make(SettingRecordResource::class));
        $this->app->make(PathParameterSchemas::class)->declare('settingKey', "The setting's key.", pattern: self::KEY_PATTERN, maxLength: self::KEY_MAX_LENGTH);
    }
}
