<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Includes\RecordInclude;
use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\AddressOnFile;
use App\Contracts\People\ChatAccounts;
use App\Contracts\People\ChildrenPendingSignIn;
use App\Contracts\People\ContactDetailsOwnership;
use App\Contracts\People\GuardianshipRepository;
use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\Minors;
use App\Contracts\People\PersonAges;
use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\People\PersonRelationships;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\PlanChildren;
use App\Contracts\People\PossibleDuplicates;
use App\Contracts\People\SignInAddressConfirmations;
use App\Contracts\People\SignInAddressRepository;
use App\Contracts\People\SuspensionRepository;
use App\Contracts\Search\SearchSource;
use App\Contracts\Tasks\TaskListReader;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\People\PersonInclude;
use App\Enums\SettingGroup;
use App\Http\Controllers\Api\People\ReadPersonNote;
use App\Http\Resources\People\PersonNote as PersonNoteResource;
use App\Jobs\People\AnnounceAgeBandChanges;
use App\Models\People\ContactPoint;
use App\Models\People\Guardianship;
use App\Models\People\Household;
use App\Models\People\HouseholdMember;
use App\Models\People\Person;
use App\Models\People\PersonGravatar;
use App\Models\People\PersonNote;
use App\Models\People\PersonPhoto;
use App\Models\People\PersonPrivatePhoto;
use App\Models\People\SignInAddressChange;
use App\Models\People\SignInAddressCheck;
use App\Models\People\Suspension;
use App\Services\Audit\AuditRecordNames;
use App\Services\Includes\RecordIncludes;
use App\Services\People\AffiliationNotices;
use App\Services\People\AffiliationPathResolver;
use App\Services\People\AffiliationReferenceHolder;
use App\Services\People\Affiliations;
use App\Services\People\AffiliationTypePathResolver;
use App\Services\People\AffiliationTypes;
use App\Services\People\AgeBandNotices;
use App\Services\People\CallingPerson;
use App\Services\People\GuardianshipService;
use App\Services\People\HouseholdPathResolver;
use App\Services\People\HouseholdService;
use App\Services\People\LegalNameChangeReasonColumn;
use App\Services\People\LegalNameLocks;
use App\Services\People\MinorService;
use App\Services\People\NoChatAccounts;
use App\Services\People\NoContactDetailsOwnership;
use App\Services\People\OnFileAddresses;
use App\Services\People\OutboundGravatarLookup;
use App\Services\People\PeopleAnnouncements;
use App\Services\People\PeopleReferenceHolder;
use App\Services\People\PeopleSearchSource;
use App\Services\People\PersonAffiliationsInclude;
use App\Services\People\PersonAgeService;
use App\Services\People\PersonIdentifications;
use App\Services\People\PersonListing;
use App\Services\People\PersonListVisibility;
use App\Services\People\PersonMergeResource;
use App\Services\People\PersonMergeService;
use App\Services\People\PersonNoteInclude;
use App\Services\People\PersonNoteReferenceHolder;
use App\Services\People\PersonNotes;
use App\Services\People\PersonPathResolver;
use App\Services\People\PersonProfileReferenceHolder;
use App\Services\People\PersonProgramFilters;
use App\Services\People\PersonReadResource;
use App\Services\People\PersonRecordService;
use App\Services\People\PersonRelationshipReader;
use App\Services\People\PersonViews;
use App\Services\People\PersonWholeFields;
use App\Services\People\PlanChildService;
use App\Services\People\PossibleDuplicateFinder;
use App\Services\People\ProfileFieldListVisibility;
use App\Services\People\ProfileFieldPathResolver;
use App\Services\People\ProgramFieldSets;
use App\Services\People\SignInAddressService;
use App\Services\People\StatedAgeColumn;
use App\Services\People\SuspensionService;
use App\Services\People\UnavailableSignInAddressConfirmations;
use App\Services\People\UnmergedPeople;
use App\Services\Scheduling\ScheduledJobEvents;
use App\Services\Tasks\Details\GuardianMissing;
use App\Support\Api\LockedRowResource;
use App\Support\Api\PathRecords;
use App\Support\Api\ReadPermission;
use App\Support\Audit\PersonFieldRecords;
use App\Support\Audit\PersonRecordReferences;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\People\AnyProfileFieldValue;
use App\Support\People\ExpiringAffiliationReason;
use App\Support\People\PeopleSettings;
use App\Support\People\PersonReferenceHolders;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\Search\SearchSources;
use App\Support\Sessions\RosterType;
use App\Support\Sessions\RosterTypes;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

/**
 * The people part (docs/design.md section 7, AGE-1, AGE-8, SSO-12, PRM-15): people and the ways to
 * reach them, the sign-in address rule, households, guardians, suspensions, likely duplicates, merging,
 * ages, and the relationships the permission function asks about.
 *
 * Each service is bound by the contract later parts call. What the part reads from parts that come later
 * (chat accounts, the import source's charge, and the confirmation of a new sign-in
 * address) is a contract here with a stand-in, bound only if that part has not bound its own. The part resolves the path parameters
 * `personId`, `guardianPersonId` and `householdId`, holds the registry every part with a reference to
 * a person adds its holder to, adds its own holder first, and declares the age bands with their check.
 * It schedules the daily notice ahead of a birthday that moves a person into another band (AGE-7).
 */
final class PeopleServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's contracts and the registry of reference holders.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(PersonNoteInclude::class);
        $this->app->singleton(PersonRepository::class, PersonRecordService::class);
        $this->app->singleton(SignInAddressRepository::class, SignInAddressService::class);
        // Whether the import is in charge reads the sign-in pages, which read the sign-in address, so the
        // service asks for it at its use and not when it is made.
        $this->app->when(SignInAddressService::class)->needs(\Closure::class)
            ->give(static fn (Application $app): \Closure => static fn (): ContactDetailsOwnership => $app->make(ContactDetailsOwnership::class));
        $this->app->singleton(AddressOnFile::class, OnFileAddresses::class);
        $this->app->singleton(PossibleDuplicates::class, PossibleDuplicateFinder::class);
        $this->app->singleton(PersonMerger::class, PersonMergeService::class);
        $this->app->singleton(SuspensionRepository::class, SuspensionService::class);
        $this->app->singleton(GuardianshipRepository::class, GuardianshipService::class);
        $this->app->singleton(HouseholdRepository::class, HouseholdService::class);
        $this->app->singleton(PlanChildren::class, PlanChildService::class);
        $this->app->singleton(ChildrenPendingSignIn::class, static fn (Application $app): ChildrenPendingSignIn => $app->make(PlanChildren::class));
        $this->app->singleton(PersonAges::class, PersonAgeService::class);
        $this->app->singleton(Minors::class, MinorService::class);
        $this->app->singleton(StatedAgeColumn::class);
        $this->app->singleton(PersonRelationships::class, PersonRelationshipReader::class);
        $this->app->singleton(PersonReferenceHolders::class);
        $this->app->singleton(LegalNameChangeReasonColumn::class);
        $this->app->singleton(PersonNotes::class);
        // Stand-ins for what other parts keep, each replaced by that part's own binding.
        $this->app->singletonIf(ChatAccounts::class, NoChatAccounts::class);
        $this->app->singletonIf(ContactDetailsOwnership::class, NoContactDetailsOwnership::class);
        $this->app->singletonIf(SignInAddressConfirmations::class, UnavailableSignInAddressConfirmations::class);
        $this->app->singleton(AffiliationNotices::class);
        $this->app->singleton(AffiliationPathResolver::class);
        $this->app->singleton(AffiliationReferenceHolder::class);
        $this->app->singleton(AffiliationTypePathResolver::class);
        $this->app->singleton(AffiliationTypes::class);
        $this->app->singleton(Affiliations::class);
        $this->app->singleton(AgeBandNotices::class);
        $this->app->singleton(AnyProfileFieldValue::class);
        $this->app->singleton(CallingPerson::class);
        $this->app->singleton(ProgramFieldSets::class);
        $this->app->singleton(ExpiringAffiliationReason::class);
        $this->app->singleton(GuardianshipService::class);
        $this->app->singleton(HouseholdPathResolver::class);
        $this->app->singleton(HouseholdService::class);
        $this->app->singleton(LegalNameLocks::class);
        $this->app->singleton(MinorService::class);
        $this->app->singleton(NoChatAccounts::class);
        $this->app->singleton(NoContactDetailsOwnership::class);
        $this->app->singleton(OnFileAddresses::class);
        $this->app->singleton(OutboundGravatarLookup::class);
        $this->app->singleton(PeopleAnnouncements::class);
        $this->app->singleton(PeopleReferenceHolder::class);
        $this->app->singleton(PeopleSearchSource::class);
        $this->app->singleton(PersonAffiliationsInclude::class);
        $this->app->singleton(PersonAgeService::class);
        $this->app->singleton(PersonProgramFilters::class);
        $this->app->singleton(PersonIdentifications::class);
        $this->app->singleton(PersonListVisibility::class);
        $this->app->singleton(PersonListing::class);
        $this->app->singleton(PersonMergeService::class);
        $this->app->singleton(PersonNoteReferenceHolder::class);
        $this->app->singleton(PersonPathResolver::class);
        $this->app->singleton(PersonProfileReferenceHolder::class);
        $this->app->singleton(PersonRecordService::class);
        $this->app->singleton(PersonRelationshipReader::class);
        $this->app->singleton(PersonViews::class);
        $this->app->singleton(PersonWholeFields::class);
        $this->app->singleton(PlanChildService::class);
        $this->app->singleton(PossibleDuplicateFinder::class);
        $this->app->singleton(ProfileFieldListVisibility::class);
        $this->app->singleton(ProfileFieldPathResolver::class);
        $this->app->singleton(UnmergedPeople::class);
        $this->app->singleton(SuspensionService::class);
        $this->app->singleton(UnavailableSignInAddressConfirmations::class);
        $this->app->singleton(PersonReadResource::class);
        $this->app->singleton(SignInAddressService::class);
    }

    /**
     * Declare the settings and their checks, resolve the part's path parameters and register the answers a
     * write's If-Match is compared with (the person's, the person a merge keeps, and an admin's note on the person),
     * register the part's own holders, name the records whose kept-apart values in the trail are a person's fields, offer the people to
     * search, declare and schedule the notice ahead of a change of age band, and declare the onboarding tool's
     * roster type, whose reads the part owns.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        // A guardianship is named by its two people, a household by its payer, and a contact point by its type and what it is for, under its person, never by its address.
        $recordNames->addNamedBy(Guardianship::class, $recordNames->joining(Guardianship::class, 'guardian_person_id', ', guardian of ', 'person_id'));
        $recordNames->addNamedBy(Household::class, $recordNames->byReference(Household::class, 'payer_person_id'));
        $recordNames->addNamedBy(ContactPoint::class, AuditRecordNames::each(static fn (ContactPoint $point): string => Str::ucfirst($point->type->words()).match (true) {
            $point->for_sign_in && $point->for_messages => ' for sign-in and messages',
            $point->for_sign_in => ' for sign-in',
            $point->for_messages => ' for messages',
            default => '',
        }));
        $recordNames->addThroughParent(PersonNote::class, PersonPhoto::class, PersonPrivatePhoto::class, SignInAddressCheck::class, Suspension::class);
        $this->app->make(AuditRecordNames::class)->add(Person::class);
        $this->app->make(AuditRecordNames::class)->addThroughParent(PersonGravatar::class, SignInAddressChange::class, HouseholdMember::class);
        $this->app->make(RosterTypes::class)->declare(new RosterType('onboarding', 'Onboarding'));
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (PeopleSettings::declarations() as $declaration) {
            $settings->declare($declaration, SettingGroup::OpsSettings);
        }
        $checks = $this->app->make(SettingChecks::class);
        foreach (PeopleSettings::checks() as $name => $check) {
            $checks->add($name, $check);
        }

        $paths = $this->app->make(PathRecords::class);
        $paths->register('personId', fn (): PathRecordResolver => $this->app->make(PersonPathResolver::class));
        $paths->registerResource(PersonReadResource::PARAMETER, fn (): PathRecordResource => $this->app->make(PersonReadResource::class));
        $paths->registerResource(PersonMergeResource::NAME, fn (): PathRecordResource => $this->app->make(PersonMergeResource::class));
        // A person's note is named by nothing of its own, and is answered under its type, held by the person's row.
        $paths->registerResource('personNote', fn (): PathRecordResource => new LockedRowResource($this->app->make(ReadPermission::class), 'personId', Person::class, ReadPersonNote::class, fn (Person $person): PersonNoteResource => PersonNoteResource::read($person, $this->app->make(PersonNotes::class))));
        $paths->register('guardianPersonId', fn (): PathRecordResolver => $this->app->make(PersonPathResolver::class));
        $paths->register('householdId', fn (): PathRecordResolver => $this->app->make(HouseholdPathResolver::class));

        $this->app->make(PersonFieldRecords::class)->add(Person::class, ContactPoint::class, Suspension::class, PersonNote::class);
        $this->app->make(PersonRecordReferences::class)->add(Household::class, Guardianship::class, HouseholdMember::class);

        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(PeopleReferenceHolder::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(PersonNoteReferenceHolder::class));
        $this->app->make(SearchSources::class)->add(SearchGroup::People, fn (): SearchSource => $this->app->make(PeopleSearchSource::class));

        $this->app->make(TaskListDeclarations::class)->declare(new TaskListDeclaration(TaskListKey::GuardianMissing, 'Guardian missing', [TaskListKey::GuardianMissing->startingRole()], fn (): TaskListReader => $this->app->make(GuardianMissing::class)));

        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (AgeBandNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }
        $this->app->make(SchedulableJobs::class)->register(AnnounceAgeBandChanges::class);
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->job(AnnounceAgeBandChanges::class)->name(AnnounceAgeBandChanges::key())->daily()
                ->timezone($this->app->make(ScheduledJobEvents::class)->organizationTimeZone());
        });
        $this->app->make(RecordIncludes::class)->add(PersonInclude::Note, fn (): RecordInclude => $this->app->make(PersonNoteInclude::class));
    }
}
