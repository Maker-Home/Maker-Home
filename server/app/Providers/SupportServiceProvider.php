<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\RandomSource;
use App\Contracts\SettingsReader;
use App\Enums\EnvironmentName;
use App\Enums\LogContextKey;
use App\Services\Activity\ActivityReader;
use App\Services\Includes\IncludeReader;
use App\Services\Lists\DayRanges;
use App\Support\CarbonClock;
use App\Support\DeclaredDefaultSettings;
use App\Support\Dev\DevelopmentCredentials;
use App\Support\Dev\DevelopmentSite;
use App\Support\Lists\DatePresetRule;
use App\Support\PublicIdGenerator;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\MasterKeyGenerator;
use App\Support\SettingDeclarations;
use App\Support\SystemRandomSource;
use App\Support\WebAddress;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Psr\Clock\ClockInterface;

/**
 * The ground every part stands on: the random source, the clock, the keyring, the setting declarations
 * and the settings reader, and a request id for every command run.
 *
 * The keyring starts the server (docs/design.md SEC-4, SEC-64). It is made from `config/app.php`'s
 * `keyring` block, and a process without `MH_ENCRYPTION_KEY` stops at boot with the reason, never with a
 * fallback key, and one outside development refuses the development key that the repository holds; so
 * does one without any of the database's host, name, account and password. The
 * commands that must work on a machine that has no key yet are the only exception: generating one,
 * listing and helping, and Composer's package discovery.
 *
 * The settings reader is bound only when no part has bound one already; this part's own answers every
 * declared setting with its default.
 */
final class SupportServiceProvider extends ServiceProvider
{
    /** The commands that run without a master key. Null is artisan with no command, which lists them. */
    private const array KEYLESS_COMMANDS = ['mh:config:generate-key', 'list', 'help', 'package:discover', null];

    /** The SHA-256 of the development master key that compose.override.yml commits, refused anywhere else. */
    private const string DEVELOPMENT_KEY_FINGERPRINT = '3839ec25e6f848719f947e74016fff323e596d31b478c27939bbafd2b06f83aa';

    /** The database settings a process cannot start without, and the variable each is read from. */
    private const array DATABASE_VARIABLES = ['host' => 'MH_DB_HOSTNAME', 'database' => 'MH_DB', 'username' => 'MH_DB_USERNAME', 'password' => 'MH_DB_PASSWORD'];

    /**
     * Bind the ground's services.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(RandomSource::class, SystemRandomSource::class);
        $this->app->singleton(ClockInterface::class, CarbonClock::class);
        $this->app->singleton(PublicIdGenerator::class);
        $this->app->singleton(SettingDeclarations::class);
        $this->app->singletonIf(SettingsReader::class, DeclaredDefaultSettings::class);
        $this->app->singleton(Keyring::class, function (): Keyring {
            /** @var array{master_key: ?string, retired_master_keys: ?string} $keys */
            $keys = config('app.keyring');

            return Keyring::fromText($keys['master_key'], $keys['retired_master_keys'], $this->app->make(RandomSource::class));
        });
        $this->app->singleton(ActivityReader::class);
        $this->app->singleton(DatePresetRule::class);
        $this->app->singleton(DayRanges::class);
        $this->app->singleton(DeclaredDefaultSettings::class);
        $this->app->singleton(DevelopmentCredentials::class);
        $this->app->singleton(DevelopmentSite::class);
        $this->app->singleton(IncludeReader::class);
        $this->app->singleton(MasterKeyGenerator::class);
        $this->app->singleton(WebAddress::class);
    }

    /**
     * Refuse to run without the master key or the database's settings, and give every command run its
     * own request id.
     *
     * @throws \RuntimeException When `MH_ENCRYPTION_KEY` or one of the `MH_DB` variables is not set and
     *                           the command needs it, or the master key is the committed development one
     *                           outside development.
     */
    public function boot(): void
    {
        if (! $this->app->runningConsoleCommand(self::KEYLESS_COMMANDS)) {
            $this->app->make(Keyring::class);
            $this->refuseTheDevelopmentKeyOutsideDevelopment();
            $this->requireDatabaseSettings();
        }

        Event::listen(CommandStarting::class, function (): void {
            Context::addIf(LogContextKey::RequestId->value, $this->app->make(PublicIdGenerator::class)->next()->value);
        });
    }

    /**
     * Stop at boot when a database setting the environment must give is missing, naming the variable,
     * rather than at the first query or against a database that is not the intended one (SEC-4). A
     * password that is set but empty is a setting.
     *
     * @throws \RuntimeException When one is not set.
     */
    private function requireDatabaseSettings(): void
    {
        $connection = config('database.default');
        foreach (self::DATABASE_VARIABLES as $setting => $variableName) {
            if (config("database.connections.{$connection}.{$setting}") === null) {
                throw new \RuntimeException("{$variableName} is not set: the server reads its database's {$setting} from the environment and has no built-in value.");
            }
        }
    }

    /**
     * Stop at boot when a process outside development runs on the development master key, which is
     * written in the repository and so protects nothing.
     *
     * @throws \RuntimeException When it does.
     */
    private function refuseTheDevelopmentKeyOutsideDevelopment(): void
    {
        $environment = config('app.env');
        $key = config('app.keyring.master_key');
        if (EnvironmentName::fromVariable(is_string($environment) ? $environment : null)->isDevelopment() || ! is_string($key)) {
            return;
        }
        if (hash_equals(self::DEVELOPMENT_KEY_FINGERPRINT, hash('sha256', $key))) {
            throw new \RuntimeException('MH_ENCRYPTION_KEY is the development key, which the repository holds; outside development the server starts only with a key of its own (mh config generate-key).');
        }
    }
}
