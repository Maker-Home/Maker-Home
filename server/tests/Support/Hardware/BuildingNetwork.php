<?php

declare(strict_types=1);

namespace Tests\Support\Hardware;

use App\Contracts\ActorContext;
use App\Contracts\SettingsReader;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Models\Settings\Setting;
use App\Services\Settings\StoredSettings;
use App\Support\Audit\Actor;
use App\Support\IntegrationKeys\IntegrationKeySettings;
use Database\Fixtures\SettingFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\StaticSettings;

/**
 * The building's network for a test (docs/design.md SEC-60): a hardware's key works only from an
 * address the setting `buildingNetworkRanges` lists, and a test's own calls come from loopback. Every
 * test case that calls with a hardware's key lets loopback in with {@see allowLoopback()} as it sets up,
 * since the run's database keeps what another test set, and a test of the rule sets the list it needs
 * with {@see set()}. Each is written through the one settings store, as the system, but an empty list,
 * which the setting's check refuses while a working key names the building's network, is written to its
 * row through the audit path; the snapshot of the settings is then read again; where the test reads its settings from a {@see StaticSettings}, the list is
 * set there too.
 */
final readonly class BuildingNetwork
{
    /** The test's own address, of both versions. */
    public const array LOOPBACK = ['127.0.0.0/8', '::1'];

    /**
     * Let a hardware's key work from loopback, where a test's calls come from, and from the address of a
     * test case that gives its calls an address of its own.
     *
     * @param  string  ...$also  More addresses and ranges, each as the setting takes it.
     */
    public static function allowLoopback(string ...$also): void
    {
        self::set([...self::LOOPBACK, ...array_values($also)]);
    }

    /**
     * Set the building's network to a list.
     *
     * @param  list<string>  $ranges  The addresses and ranges; none refuses every hardware's key.
     */
    public static function set(array $ranges): void
    {
        $actor = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'test:buildingNetwork');
        app(ActorContext::class)->actingAs($actor, static fn (): mixed => $ranges === [] ? self::empty() : app(SettingFixture::class)->set(IntegrationKeySettings::BUILDING_NETWORK_RANGES, $ranges));
        app(StoredSettings::class)->refresh();
        $reader = app()->get(SettingsReader::class);
        if ($reader instanceof StaticSettings) {
            $reader->set(IntegrationKeySettings::BUILDING_NETWORK_RANGES, $ranges);
        }
    }

    /**
     * Empty the list, written to the setting's row through the audit path and past the setting's check:
     * the check refuses emptying it while a working key names it, and the run's database keeps the keys
     * other tests made.
     */
    private static function empty(): Setting
    {
        return DB::transaction(static function (): Setting {
            $row = (new Setting)->newQuery()->where('name', IntegrationKeySettings::BUILDING_NETWORK_RANGES)->lockForUpdate()->first()
                ?? new Setting(['name' => IntegrationKeySettings::BUILDING_NETWORK_RANGES]);
            $row->value = '[]';
            $row->encrypted_value = null;
            $row->save();

            return $row;
        });
    }
}
