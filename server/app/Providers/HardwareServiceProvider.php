<?php

declare(strict_types=1);

namespace App\Providers;

use App\Console\Commands\Hardware\MakeReleaseKeyCommand;
use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Enums\Catalogue\HardwareType;
use App\Enums\SettingGroup;
use App\Http\Controllers\Api\Hardware\ReadHardware;
use App\Http\Resources\Hardware\Hardware as HardwareResource;
use App\Models\Hardware\Hardware;
use App\Models\HardwareReleases\HardwareRelease;
use App\Services\Audit\AuditRecordNames;
use App\Services\Files\StoredFiles;
use App\Services\Hardware\AccessCardReaders;
use App\Services\Hardware\CheckInTabletResources;
use App\Services\Hardware\CredentialTypesColumn;
use App\Services\Hardware\HardwareChanges;
use App\Services\Hardware\HardwareHealth;
use App\Services\Hardware\HardwareKeySend;
use App\Services\Hardware\HardwareList;
use App\Services\Hardware\HardwarePathResolver;
use App\Services\Hardware\HardwarePlaces;
use App\Services\Hardware\HardwarePointing;
use App\Services\Hardware\HardwareReferenceHolder;
use App\Services\Hardware\HardwareResources;
use App\Services\Hardware\HardwareSecretSettings;
use App\Services\Hardware\HardwareService;
use App\Services\Hardware\LegacyHardware;
use App\Services\Hardware\PointedSessions;
use App\Services\HardwareReleases\HardwareReleaseKeys;
use App\Services\HardwareReleases\HardwareReleaseOrders;
use App\Services\HardwareReleases\HardwareReleasePathResolver;
use App\Services\HardwareReleases\HardwareReleaseResources;
use App\Services\HardwareReleases\HardwareReleases;
use App\Services\HardwareReleases\HardwareReleaseStatements;
use App\Services\HardwareReleases\HardwareTypePathResolver;
use App\Services\HardwareReleases\ReleaseVersionPathResolver;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\Api\Caller;
use App\Support\Api\LockedRowResource;
use App\Support\Api\PathRecords;
use App\Support\Api\ReadPermission;
use App\Support\Contract\PathParameterSchemas;
use App\Support\Files\FilePurposes;
use App\Support\Hardware\HardwareSettings;
use App\Support\Hardware\Types\CameraBarcodeReader;
use App\Support\Hardware\Types\CheckInTablet;
use App\Support\Hardware\Types\LegacyReader;
use App\Support\Hardware\Types\Reader;
use App\Support\Hardware\Types\WallDisplay;
use App\Support\HardwareReleases\ReleaseVersion;
use App\Support\People\PersonReferenceHolders;
use App\Support\SettingDeclarations;
use App\Support\Settings\ReencryptableStores;
use App\Support\Settings\SettingChecks;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\ServiceProvider;

/**
 * The hardware part (docs/design.md D38, HW-3, MEM-14): what the organization attaches or places, each
 * piece of a type, set up by an integration key tied to it.
 *
 * It binds the part's services; resolves the path parameter `hardwareId`, which names its record, and those
 * of the releases (HW-15): `hardwareReleaseId`, which names a release, and `hardwareType` and
 * `releaseVersion`, a type and a version, declaring the two that are not ids;
 * registers its holder of references to people, so a merge moves who added a piece, who pointed it and who
 * ordered its release, and who uploaded each release, to the person kept; declares the purpose a release's
 * program is kept under (HW-15); declares its settings, which let legacy hardware call over plain HTTP
 * (SEC-68), with its check and the lock taken before it, and say where it calls (HW-4), with its check; and registers the keys releases are signed with as
 * a re-encryptable store, made by {@see MakeReleaseKeyCommand}.
 */
final class HardwareServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's services, and whether a piece keeps what it reads, asked once a process.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(HardwareService::class);
        $this->app->singleton(HardwareResources::class);
        $this->app->singleton(CredentialTypesColumn::class);
        // Makes the file store only when a file is asked for, so a part that takes it as it is made never
        // makes the store early.
        $this->app->singleton(HardwareReleases::class, static fn (Application $app): HardwareReleases => new HardwareReleases(
            static fn (): StoredFiles => $app->make(StoredFiles::class),
            $app->make(ConnectionResolverInterface::class),
            $app->make(KeyColumns::class),
            $app->make(HardwareService::class),
        ));
        $this->app->singleton(AccessCardReaders::class);
        $this->app->singleton(CameraBarcodeReader::class);
        $this->app->singleton(CheckInTablet::class);
        $this->app->singleton(CheckInTabletResources::class);
        $this->app->singleton(HardwareChanges::class);
        $this->app->singleton(HardwareList::class);
        $this->app->singleton(HardwarePathResolver::class);
        $this->app->singleton(HardwarePlaces::class);
        $this->app->singleton(HardwarePointing::class);
        $this->app->singleton(HardwareReferenceHolder::class);
        $this->app->singleton(HardwareSecretSettings::class);
        $this->app->singleton(LegacyHardware::class);
        $this->app->singleton(LegacyReader::class);
        $this->app->singleton(PointedSessions::class);
        $this->app->singleton(Reader::class);
        $this->app->singleton(WallDisplay::class);
        $this->app->singleton(HardwareReleaseResources::class);
        $this->app->singleton(HardwareReleaseKeys::class);
        $this->app->singleton(HardwareReleaseOrders::class);
        $this->app->singleton(HardwareReleasePathResolver::class);
        $this->app->singleton(HardwareReleaseStatements::class);
        $this->app->singleton(HardwareTypePathResolver::class);
        $this->app->singleton(ReleaseVersionPathResolver::class);
        $this->app->singleton(HardwareHealth::class);
        $this->app->singleton(HardwareKeySend::class);
    }

    /**
     * Add the path parameter with its record's answer, the holder, the releases' purpose, the setting of
     * plain HTTP for legacy hardware with its check and its first lock, and the store of their keys.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        // A release is named by its hardware type and its version.
        $recordNames->addNamedBy(HardwareRelease::class, AuditRecordNames::each(static fn (HardwareRelease $release): string => $release->hardware_type.' '.$release->version));
        $this->app->make(AuditRecordNames::class)->add(Hardware::class);
        $paths = $this->app->make(PathRecords::class);
        $paths->register('hardwareId', fn (): PathRecordResolver => $this->app->make(HardwarePathResolver::class));
        $paths->registerResource('hardwareId', fn (): PathRecordResource => new LockedRowResource($this->app->make(ReadPermission::class), 'hardwareId', Hardware::class, ReadHardware::class, fn (Hardware $hardware, Caller $caller): HardwareResource => $this->app->make(HardwareResources::class)->one($hardware, $caller)));
        $paths->register('hardwareType', fn (): PathRecordResolver => $this->app->make(HardwareTypePathResolver::class));
        $paths->register('releaseVersion', fn (): PathRecordResolver => $this->app->make(ReleaseVersionPathResolver::class));
        $paths->register('hardwareReleaseId', fn (): PathRecordResolver => $this->app->make(HardwareReleasePathResolver::class));
        $schemas = $this->app->make(PathParameterSchemas::class);
        $schemas->declare('hardwareType', 'The key of a type of hardware.', enum: HardwareType::class);
        $schemas->declare('releaseVersion', 'A release\'s version: numbers with dots, such as 0.4.0, at most '.ReleaseVersion::MOST_CHARACTERS.' characters.', pattern: '^[0-9]+(\\.[0-9]+)*$', maxLength: ReleaseVersion::MOST_CHARACTERS);
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(HardwareReferenceHolder::class));
        $this->app->make(FilePurposes::class)->declare(HardwareReleases::purpose());
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (HardwareSettings::declarations() as $declaration) {
            $settings->declare($declaration, SettingGroup::OpsSettings);
        }
        // Turned on only while legacy hardware is in use, asked under the lock a revoke of its key and a retire take too.
        $checks = $this->app->make(SettingChecks::class);
        $checks->add(HardwareSettings::PLAIN_HTTP_ENABLED, HardwareSettings::plainHttpCheck(fn (): bool => $this->app->make(LegacyHardware::class)->anyInUse()));
        $checks->lockFirst(HardwareSettings::PLAIN_HTTP_ENABLED, HardwareSettings::LEGACY_LOCK);
        $checks->add(HardwareSettings::SERVER_ADDRESS, HardwareSettings::serverAddressCheck());
        // Added once the application has booted, so the settings' store, which every other store's walk
        // follows, is ahead of it whatever order the parts boot in.
        $this->app->booted(function (): void {
            $this->app->make(ReencryptableStores::class)->add('hardwareReleaseKeys', fn (): HardwareReleaseKeys => $this->app->make(HardwareReleaseKeys::class));
            $this->app->make(ReencryptableStores::class)->add('hardwareSecretSettings', fn (): HardwareSecretSettings => $this->app->make(HardwareSecretSettings::class));
        });
    }
}
