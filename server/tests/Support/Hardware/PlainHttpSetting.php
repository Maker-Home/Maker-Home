<?php

declare(strict_types=1);

namespace Tests\Support\Hardware;

use App\Contracts\ActorContext;
use App\Contracts\SettingsReader;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\HardwareType;
use App\Enums\CredentialType;
use App\Models\Hardware\Hardware;
use App\Services\Hardware\HardwareService;
use App\Services\Settings\StoredSettings;
use App\Support\Audit\Actor;
use App\Support\Hardware\HardwareSettings;
use Database\Fixtures\SettingFixture;
use Tests\Support\StaticSettings;

/**
 * Plain HTTP for legacy hardware in a test (docs/design.md SEC-68, HW-4): the setting `legacyHardwarePlainHttpEnabled`
 * and the legacy hardware it asks for, and the address legacy hardware calls ({@see serverAddress()}). The run's database keeps what another test left, a legacy piece with a
 * working key and the setting on among it, so a test sets the setting it needs with {@see set()}, and a test
 * that needs no legacy hardware in use retires every piece of it with {@see noneLeft()}. Each is written as the
 * system, through the one settings store and the hardware's own retire; the snapshot of the settings is then read
 * again, and where the test reads its settings from a {@see StaticSettings}, the setting is set there too.
 */
final readonly class PlainHttpSetting
{
    /**
     * Turn the setting on or off. On needs legacy hardware left, as the setting's check asks.
     *
     * @param  bool  $on  Whether it is to be on.
     *
     * @throws \InvalidArgumentException When it is refused on: no legacy hardware is left.
     */
    public static function set(bool $on): void
    {
        self::asSystem(static fn (): array => app(SettingFixture::class)->set(HardwareSettings::PLAIN_HTTP_ENABLED, $on));
        self::reread($on);
    }

    /**
     * Set the address at which legacy hardware reaches this server (HW-4).
     *
     * @param  string  $address  The address; empty for none.
     */
    public static function serverAddress(string $address): void
    {
        self::asSystem(static fn (): array => app(SettingFixture::class)->set(HardwareSettings::SERVER_ADDRESS, $address));
        app(StoredSettings::class)->refresh();
        $reader = app()->get(SettingsReader::class);
        if ($reader instanceof StaticSettings) {
            $reader->set(HardwareSettings::SERVER_ADDRESS, $address);
        }
    }

    /**
     * Retire every piece of legacy hardware that is not retired, which revokes its keys, so that none is in
     * use, which turns the setting off.
     */
    public static function noneLeft(): void
    {
        foreach ((new Hardware)->newQuery()->where('type', HardwareType::LegacyReader->value)->whereNull('retired_at')->orderBy('id')->get() as $piece) {
            self::asSystem(static function () use ($piece): bool {
                app(HardwareService::class)->retire($piece);

                return true;
            });
        }
        self::reread(false);
    }

    /**
     * Read the settings again where the process keeps them.
     *
     * @param  bool  $on  What the setting now is.
     */
    private static function reread(bool $on): void
    {
        app(StoredSettings::class)->refresh();
        $reader = app()->get(SettingsReader::class);
        if ($reader instanceof StaticSettings) {
            $reader->set(HardwareSettings::PLAIN_HTTP_ENABLED, $on);
        }
    }

    /**
     * Do some work as the system.
     *
     * @template TResult
     *
     * @param  \Closure(): TResult  $work  The work.
     * @return TResult
     */
    private static function asSystem(\Closure $work): mixed
    {
        $actor = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'test:plainHttp');

        return app(ActorContext::class)->actingAs($actor, $work);
    }
}
