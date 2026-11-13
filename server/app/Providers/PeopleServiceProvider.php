<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Contracts\People\Guardianships;
use App\Contracts\People\Households;
use App\Contracts\People\PersonAges;
use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRecords;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\People\PersonRelationships;
use App\Contracts\People\PossibleDuplicates;
use App\Contracts\People\SignInAddresses;
use App\Contracts\People\Suspensions;
use App\Services\People\GuardianshipService;
use App\Services\People\HouseholdPathResolver;
use App\Services\People\HouseholdService;
use App\Services\People\PeopleReferenceHolder;
use App\Services\People\PersonAgeService;
use App\Services\People\PersonMergeService;
use App\Services\People\PersonPathResolver;
use App\Services\People\PersonRecordService;
use App\Services\People\PersonRelationshipReader;
use App\Services\People\PossibleDuplicateFinder;
use App\Services\People\SignInAddressService;
use App\Services\People\SuspensionService;
use App\Support\Api\PathRecords;
use App\Support\People\PeopleSettings;
use App\Support\People\PersonReferenceHolders;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Support\ServiceProvider;

/**
 * The people part (docs/design.md section 7, AGE-1, AGE-8, SSO-12, PRM-15): people and the ways to
 * reach them, the sign-in address rule, households, guardians, suspensions, likely duplicates, merging,
 * ages, and the relationships the permission function asks about.
 *
 * Each service is bound by the contract later parts call. The part resolves the path parameters
 * `personId`, `guardianPersonId` and `householdId`, holds the registry every part with a reference to
 * a person adds its holder to, adds its own holder first, and declares the age bands with their check.
 */
final class PeopleServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's contracts and the registry of reference holders.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(PersonRecords::class, PersonRecordService::class);
        $this->app->singleton(SignInAddresses::class, SignInAddressService::class);
        $this->app->singleton(PossibleDuplicates::class, PossibleDuplicateFinder::class);
        $this->app->singleton(PersonMerger::class, PersonMergeService::class);
        $this->app->singleton(Suspensions::class, SuspensionService::class);
        $this->app->singleton(Guardianships::class, GuardianshipService::class);
        $this->app->singleton(Households::class, HouseholdService::class);
        $this->app->singleton(PersonAges::class, PersonAgeService::class);
        $this->app->singleton(PersonRelationships::class, PersonRelationshipReader::class);
        $this->app->singleton(PersonReferenceHolders::class);
    }

    /**
     * Declare the settings and their checks, resolve the part's path parameters, and register the
     * part's own holder.
     */
    public function boot(): void
    {
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (PeopleSettings::declarations() as $declaration) {
            $settings->declare($declaration);
        }
        $checks = $this->app->make(SettingChecks::class);
        foreach (PeopleSettings::checks() as $name => $check) {
            $checks->add($name, $check);
        }

        $paths = $this->app->make(PathRecords::class);
        $paths->register('personId', fn (): PathRecordResolver => $this->app->make(PersonPathResolver::class));
        $paths->register('guardianPersonId', fn (): PathRecordResolver => $this->app->make(PersonPathResolver::class));
        $paths->register('householdId', fn (): PathRecordResolver => $this->app->make(HouseholdPathResolver::class));

        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(PeopleReferenceHolder::class));
    }
}
