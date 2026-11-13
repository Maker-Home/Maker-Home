<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\RandomSource;
use App\Contracts\SettingsReader;
use App\Enums\LogContextKey;
use App\Support\CarbonClock;
use App\Support\DeclaredDefaultSettings;
use App\Support\PublicIdGenerator;
use App\Support\Secrets\Keyring;
use App\Support\SettingDeclarations;
use App\Support\SystemRandomSource;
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
 * fallback key. The commands that must work on a machine that has no key yet are the only exception:
 * generating one, listing and helping, and Composer's package discovery.
 *
 * The settings reader is bound only when no part has bound one already: until the settings part stores
 * settings, every declared setting answers with its default.
 */
final class SupportServiceProvider extends ServiceProvider
{
    /** The commands that run without a master key. Null is artisan with no command, which lists them. */
    private const array KEYLESS_COMMANDS = ['mh:config:generate-key', 'list', 'help', 'package:discover', null];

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
    }

    /**
     * Refuse to run without the master key, and give every command run its own request id.
     *
     * @throws \RuntimeException When `MH_ENCRYPTION_KEY` is not set and the command needs it.
     */
    public function boot(): void
    {
        if (! $this->app->runningConsoleCommand(self::KEYLESS_COMMANDS)) {
            $this->app->make(Keyring::class);
        }

        Event::listen(CommandStarting::class, function (): void {
            Context::addIf(LogContextKey::RequestId->value, $this->app->make(PublicIdGenerator::class)->next()->value);
        });
    }
}
