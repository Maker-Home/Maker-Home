<?php

declare(strict_types=1);

namespace App\Providers;

use App\Console\Commands\OneOff\ReencryptSecretsCommand;
use App\Console\Commands\OneOff\RemoveUnreadableValueCommand;
use App\Console\Commands\Scheduling\RunScheduledJobCommand;
use App\Contracts\PathRecordResolver;
use App\Contracts\SettingsReader;
use App\Services\Api\IdempotentAnswerSecrets;
use App\Services\Audit\AuditSensitiveValueSecrets;
use App\Services\Audit\WorkingStore;
use App\Services\Settings\ProcessMasterKeys;
use App\Services\Settings\SettingPathResolver;
use App\Services\Settings\SettingSecrets;
use App\Services\Settings\SettingsStore;
use App\Services\Settings\StoredSettings;
use App\Support\Api\PathRecords;
use App\Support\Contract\PathParameterSchemas;
use App\Support\Secrets\Keyring;
use App\Support\Settings\ReencryptableStores;
use App\Support\Settings\SettingChecks;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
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
        $this->app->when(RemoveUnreadableValueCommand::class)->needs(IdempotentAnswerSecrets::class)->give(static fn (Application $app): IdempotentAnswerSecrets => (new \ReflectionClass(IdempotentAnswerSecrets::class))
            ->newLazyProxy(static fn (): IdempotentAnswerSecrets => $app->make(IdempotentAnswerSecrets::class)));
        // Counted as running for the queue's time for a claimed job, which is longer than any job runs.
        $this->app->singleton(ProcessMasterKeys::class, static fn (Application $app): ProcessMasterKeys => (new \ReflectionClass(ProcessMasterKeys::class))
            ->newLazyGhost(static function (ProcessMasterKeys $keys) use ($app): void {
                $keys->__construct(
                    $app->make(WorkingStore::class),
                    $app->make(Keyring::class),
                    $app->make(ClockInterface::class),
                    (string) gethostname(),
                    (int) config('queue.connections.database.retry_after') + ProcessMasterKeys::REPORT_SECONDS,
                    ! $app->runningUnitTests(),
                );
            }));
    }

    /**
     * Say which master key this process holds. Null, since an answer to the worker's turn of its loop that
     * is not null would stop it.
     *
     * @param  string  $kind  What the process is.
     */
    private function reported(string $kind): null
    {
        $this->app->make(ProcessMasterKeys::class)->report($kind);

        return null;
    }

    /**
     * Register the settings' re-encryptable store, hear from each worker and scheduler which master key
     * it holds, resolve `settingKey` in a path, and say what it holds.
     */
    public function boot(): void
    {
        $this->app->make(ReencryptableStores::class)->add('settings', fn (): SettingSecrets => $this->app->make(SettingSecrets::class));
        Event::listen(Looping::class, fn (): null => $this->reported('worker'));
        Event::listen(WorkerStopping::class, function (): void {
            $this->app->make(ProcessMasterKeys::class)->stopped('worker');
        });
        Event::listen(CommandStarting::class, function (CommandStarting $starting): void {
            if (in_array($starting->command, self::SCHEDULER_COMMANDS, true)) {
                $this->reported('scheduler');
            }
        });

        $this->app->make(PathRecords::class)->register('settingKey', fn (): PathRecordResolver => $this->app->make(SettingPathResolver::class));
        $this->app->make(PathParameterSchemas::class)->declare('settingKey', "The setting's key.", pattern: self::KEY_PATTERN, maxLength: self::KEY_MAX_LENGTH);
    }
}
