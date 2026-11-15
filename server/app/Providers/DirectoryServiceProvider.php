<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonReferenceHolder;
use App\Models\People\ProfileFieldValue;
use App\Services\Directory\DirectoryListings;
use App\Services\Directory\DirectoryReferenceHolder;
use App\Services\People\PersonPhotos;
use App\Services\People\ProfileFieldPathResolver;
use App\Services\People\ProfileFields;
use App\Support\Api\PathRecords;
use App\Support\Audit\PersonFieldRecords;
use App\Support\Contract\PathParameterSchemas;
use App\Support\Directory\DirectorySettings;
use App\Support\Files\FilePurposes;
use App\Support\People\PersonReferenceHolders;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Support\ServiceProvider;

/**
 * The directory part, with the fields the organization defines and the photo it adds to a person's
 * profile (docs/design.md MEM-13, DIR-1 to DIR-4): the fields and people's values of them, a person's one
 * photo kept through the stored files, a person's choices for the member directory, and the one answer to
 * what the directory shows of whom.
 *
 * It declares the photo's file purpose and the search's limit, a setting of its own, resolves and
 * declares the path parameter `profileFieldKey`,
 * registers its holder of references to people for a merge, and names a field's value as a record of a
 * person's fields in the trail. The directory itself is reached through a permission every person in good
 * standing or grace holds and no key or personal token can, which the permission function answers.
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
        $this->app->singleton(DirectoryListings::class);
    }

    /**
     * Declare the photo's purpose, the search's limit, the path parameter, the holder and the record's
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

        $this->app->make(PathRecords::class)->register('profileFieldKey', fn (): PathRecordResolver => $this->app->make(ProfileFieldPathResolver::class));
        $this->app->make(PathParameterSchemas::class)->declare('profileFieldKey', 'The key of a field in use.', pattern: ProfileFieldPathResolver::KEY_PATTERN, maxLength: ProfileFieldPathResolver::KEY_MAX_LENGTH);

        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(DirectoryReferenceHolder::class));
        $this->app->make(PersonFieldRecords::class)->add(ProfileFieldValue::class);
    }
}
