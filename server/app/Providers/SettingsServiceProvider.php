<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Contracts\SettingsReader;
use App\Services\Api\IdempotentAnswerSecrets;
use App\Services\Audit\AuditSensitiveValueSecrets;
use App\Services\Settings\SettingPathResolver;
use App\Services\Settings\SettingSecrets;
use App\Services\Settings\SettingsStore;
use App\Services\Settings\StoredSettings;
use App\Support\Api\PathRecords;
use App\Support\Contract\PathParameterSchemas;
use App\Support\Settings\ReencryptableStores;
use App\Support\Settings\SettingChecks;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * The settings part (docs/design.md OPS-9, OPS-16, SEC-4, SEC-64): the stored settings and the one
 * reader of them, which takes the place of the ground's reader of declared defaults, the store every
 * write goes through, the checks the parts add to their settings, the stores of values kept under the
 * master key that `mh oneoff reencrypt-secrets` walks, with the settings' own first and then those of
 * the audit trail's kept-apart values and the kept idempotent answers, and `settingKey` in a path.
 *
 * Each part still declares its own settings in its own service provider; this part declares none.
 */
final class SettingsServiceProvider extends ServiceProvider
{
    /** What a setting's key is, as the contract writes the path parameter. */
    private const string KEY_PATTERN = '^[a-z][A-Za-z0-9]*(\.[a-z][A-Za-z0-9]*)*$';

    /** The longest key. */
    private const int KEY_MAX_LENGTH = 80;

    /**
     * Bind the reader in place of the declared defaults, unless something bound one before the providers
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
    }

    /**
     * Register the settings' re-encryptable store, the trail's and the kept answers', resolve
     * `settingKey` in a path, and say what it holds.
     */
    public function boot(): void
    {
        $stores = $this->app->make(ReencryptableStores::class);
        $stores->add('settings', fn (): SettingSecrets => $this->app->make(SettingSecrets::class));
        $stores->add('auditSensitiveValues', fn (): AuditSensitiveValueSecrets => $this->app->make(AuditSensitiveValueSecrets::class));
        $stores->add('idempotentAnswers', fn (): IdempotentAnswerSecrets => $this->app->make(IdempotentAnswerSecrets::class));

        $this->app->make(PathRecords::class)->register('settingKey', fn (): PathRecordResolver => $this->app->make(SettingPathResolver::class));
        $this->app->make(PathParameterSchemas::class)->declare('settingKey', "The setting's key.", pattern: self::KEY_PATTERN, maxLength: self::KEY_MAX_LENGTH);
    }
}
