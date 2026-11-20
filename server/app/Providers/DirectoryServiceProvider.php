<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonPhotoFiles;
use App\Contracts\People\PersonReferenceHolder;
use App\Models\People\ProfileFieldValue;
use App\Services\Directory\DirectoryListings;
use App\Services\Directory\DirectoryReferenceHolder;
use App\Services\Files\StoredFiles;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\People\PersonOrientationPhotos;
use App\Services\People\PersonPhotoFileReader;
use App\Services\People\PersonPhotos;
use App\Services\People\ProfileFieldPathResolver;
use App\Services\People\ProfileFields;
use App\Services\People\TakenColumns;
use App\Support\Api\PathRecords;
use App\Support\Audit\PersonFieldRecords;
use App\Support\Contract\PathParameterSchemas;
use App\Support\Directory\DirectorySettings;
use App\Support\Files\FilePurposes;
use App\Support\People\PersonReferenceHolders;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\ServiceProvider;
use Psr\Clock\ClockInterface;

/**
 * The directory part, with the fields the organization defines and the photos it adds to a person's
 * profile (docs/design.md MEM-13, DIR-1 to DIR-4): the fields and people's values of them, the photo a
 * person gives and the one taken at orientation, each kept through the stored files, a person's choices
 * for the member directory, and the one answer to what the directory shows of whom. The other parts reach
 * the two photos through {@see PersonPhotoFiles}.
 *
 * It declares the two photos' file purposes and the search's limit, a setting of its own, resolves and
 * declares the path parameter `profileFieldKey`,
 * registers its holder of references to people for a merge, and names a field's value as a record of a
 * person's fields in the trail. The directory itself is reached through a permission every person in good
 * standing or grace holds, with a personal token too, and no key can, which the permission function answers.
 */
final class DirectoryServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's services.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(ProfileFields::class);
        $this->app->singleton(PersonPhotos::class);
        // The two below make the file store only when a file is asked for, so a part that takes them as it
        // is made never makes the store early.
        $this->app->singleton(TakenColumns::class);
        $this->app->singleton(PersonOrientationPhotos::class, static fn (Application $app): PersonOrientationPhotos => new PersonOrientationPhotos(
            static fn (): StoredFiles => $app->make(StoredFiles::class),
            $app->make(ConnectionResolverInterface::class),
            $app->make(TakenColumns::class),
            $app->make(ClockInterface::class),
            $app->make(KeyColumns::class),
            $app->make(IntegrationKeyService::class),
        ));
        $this->app->singleton(PersonPhotoFiles::class, static fn (Application $app): PersonPhotoFileReader => new PersonPhotoFileReader(
            static fn (): PersonPhotos => $app->make(PersonPhotos::class),
            static fn (): PersonOrientationPhotos => $app->make(PersonOrientationPhotos::class),
        ));
        $this->app->singleton(DirectoryListings::class);
    }

    /**
     * Declare the photos' purposes, the search's limit, the path parameter, the holder and the record's
     * person fields.
     */
    public function boot(): void
    {
        $settings = $this->app->make(SettingDeclarations::class);
        $checks = $this->app->make(SettingChecks::class);
        foreach (DirectorySettings::declarations() as $declaration) {
            $settings->declare($declaration);
            $checks->add($declaration->name, SettingChecks::atLeast(1));
        }
        $this->app->make(FilePurposes::class)->declare(PersonPhotos::purpose());
        $this->app->make(FilePurposes::class)->declare(PersonOrientationPhotos::purpose());

        $this->app->make(PathRecords::class)->register('profileFieldKey', fn (): PathRecordResolver => $this->app->make(ProfileFieldPathResolver::class));
        $this->app->make(PathParameterSchemas::class)->declare('profileFieldKey', 'The key of a field in use.', pattern: ProfileFieldPathResolver::KEY_PATTERN, maxLength: ProfileFieldPathResolver::KEY_MAX_LENGTH);

        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(DirectoryReferenceHolder::class));
        $this->app->make(PersonFieldRecords::class)->add(ProfileFieldValue::class);
    }
}
