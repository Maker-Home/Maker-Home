<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\GravatarLookup;
use App\Contracts\People\PersonPhotoFiles;
use App\Contracts\People\PersonReferenceHolder;
use App\Enums\SettingGroup;
use App\Http\Controllers\Api\People\ListProfileFields;
use App\Http\Controllers\Api\WebsiteDirectory\ReadWebsiteDirectoryListing;
use App\Http\Resources\People\ProfileField as ProfileFieldResource;
use App\Http\Resources\WebsiteDirectory\WebsiteDirectoryListing;
use App\Jobs\People\LookUpGravatars;
use App\Models\People\Person;
use App\Models\People\ProfileField;
use App\Models\People\ProfileFieldValue;
use App\Models\WebsiteDirectory\WebsiteDirectoryListing as WebsiteDirectoryListingRecord;
use App\Services\Audit\AuditRecordNames;
use App\Services\Files\StoredFiles;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\People\OutboundGravatarLookup;
use App\Services\People\PersonGravatars;
use App\Services\People\PersonPhotoFileReader;
use App\Services\People\PersonPhotos;
use App\Services\People\PersonPrivatePhotos;
use App\Services\People\PersonProfileReferenceHolder;
use App\Services\People\ProfileFieldPathResolver;
use App\Services\People\ProfileFields;
use App\Services\People\TakenColumns;
use App\Services\People\UnmergedPeople;
use App\Services\WebsiteDirectory\WebsiteDirectoryListings;
use App\Support\Api\LockedRowResource;
use App\Support\Api\PathRecords;
use App\Support\Api\ReadPermission;
use App\Support\Audit\PersonFieldRecords;
use App\Support\Contract\PathParameterSchemas;
use App\Support\Files\FilePurposes;
use App\Support\Files\PictureUrls;
use App\Support\People\PersonReferenceHolders;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use App\Support\WebsiteDirectory\WebsiteDirectorySettings;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\ServiceProvider;
use Psr\Clock\ClockInterface;

/**
 * The person profile part, with the fields the organization defines and the photos it adds to a person's
 * profile (docs/design.md MEM-13, DIR-1 to DIR-4): the fields and people's values of them, the photo a
 * person gives and the one taken at orientation, each kept through the stored files, a person's choices
 * for the website directory, and the one answer to what the website directory shows of whom. The other parts reach
 * the two photos through {@see PersonPhotoFiles}, and an answer gives each picture as its read's address ({@see PictureUrls}).
 *
 * Where a person gave no photo, their Gravatar is their picture in its place ({@see PersonGravatars}): the
 * part declares its file purpose and its setting, binds its lookup, and schedules the job that looks
 * pictures up every ten minutes.
 *
 * It declares the two photos' file purposes and the search's limit, a setting of its own, resolves and
 * declares the path parameter `profileFieldKey`,
 * registers its holder of references to people for a merge, and names a field's value as a record of a
 * person's fields in the trail. The website directory itself is reached through a permission every person in good
 * standing or grace holds, with a personal token too, and no key can, which the permission function answers.
 */
final class PersonProfileServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's services.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(ProfileFields::class);
        $this->app->singleton(PersonPhotos::class);
        $this->app->singleton(PersonGravatars::class);
        $this->app->singleton(GravatarLookup::class, OutboundGravatarLookup::class);
        // The two below make the file store only when a file is asked for, so a part that takes them as it
        // is made never makes the store early.
        $this->app->singleton(TakenColumns::class);
        $this->app->singleton(PersonPrivatePhotos::class, static fn (Application $app): PersonPrivatePhotos => new PersonPrivatePhotos(
            static fn (): StoredFiles => $app->make(StoredFiles::class),
            $app->make(ConnectionResolverInterface::class),
            $app->make(TakenColumns::class),
            $app->make(ClockInterface::class),
            $app->make(KeyColumns::class),
            $app->make(IntegrationKeyService::class),
            $app->make(UnmergedPeople::class),
        ));
        $this->app->singleton(PersonPhotoFiles::class, static fn (Application $app): PersonPhotoFileReader => new PersonPhotoFileReader(
            static fn (): PersonPhotos => $app->make(PersonPhotos::class),
            static fn (): PersonPrivatePhotos => $app->make(PersonPrivatePhotos::class),
        ));
        $this->app->singleton(WebsiteDirectoryListings::class);
        $this->app->singleton(PictureUrls::class, static fn (): PictureUrls => new PictureUrls((string) config('app.url')));
    }

    /**
     * Declare the photos' purposes, the Gravatar's purpose, setting and job, the search's limit, the path parameter and the answers a write's
     * If-Match is compared with (a field's and a person's listing), the holder and the record's person fields.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        $recordNames->addThroughParent(ProfileFieldValue::class, WebsiteDirectoryListingRecord::class);
        $this->app->make(AuditRecordNames::class)->add(ProfileField::class);
        $settings = $this->app->make(SettingDeclarations::class);
        $checks = $this->app->make(SettingChecks::class);
        foreach (WebsiteDirectorySettings::declarations() as $declaration) {
            $settings->declare($declaration, SettingGroup::OpsSettings);
            $checks->add($declaration->name, SettingChecks::atLeast(1));
        }
        $this->app->make(FilePurposes::class)->declare(PersonPhotos::purpose());
        $this->app->make(FilePurposes::class)->declare(PersonPrivatePhotos::purpose());
        $this->app->make(FilePurposes::class)->declare(PersonGravatars::purpose());
        $settings->declare(PersonGravatars::declaration(), SettingGroup::OpsSettings);
        $this->app->make(SchedulableJobs::class)->register(LookUpGravatars::class);
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(LookUpGravatars::class)->name(LookUpGravatars::key())->everyTenMinutes();
        });

        $paths = $this->app->make(PathRecords::class);
        $paths->register('profileFieldKey', fn (): PathRecordResolver => $this->app->make(ProfileFieldPathResolver::class));
        // A field has no read of one: its answer is its row of the list of fields.
        $paths->registerResource('profileFieldKey', fn (): PathRecordResource => new LockedRowResource($this->app->make(ReadPermission::class), 'profileFieldKey', ProfileField::class, ListProfileFields::class, fn (ProfileField $field): ProfileFieldResource => ProfileFieldResource::of($field, $this->app->make(ProfileFields::class)->valueCount($field))));
        // A person's listing is named by nothing of its own, and is answered under its type, held by the person's row.
        $paths->registerResource('websiteDirectoryListing', fn (): PathRecordResource => new LockedRowResource($this->app->make(ReadPermission::class), 'personId', Person::class, ReadWebsiteDirectoryListing::class, fn (Person $person): WebsiteDirectoryListing => WebsiteDirectoryListing::read($person, $this->app->make(WebsiteDirectoryListings::class))));
        $this->app->make(PathParameterSchemas::class)->declare('profileFieldKey', 'The key of a field in use.', pattern: ProfileFieldPathResolver::KEY_PATTERN, maxLength: ProfileFieldPathResolver::KEY_MAX_LENGTH);

        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(PersonProfileReferenceHolder::class));
        $this->app->make(PersonFieldRecords::class)->add(ProfileFieldValue::class);
    }
}
