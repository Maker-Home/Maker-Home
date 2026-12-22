<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Access\AccessAgeLines;
use App\Contracts\Access\AccessCertifications;
use App\Contracts\Access\AccessDoors;
use App\Contracts\Access\AccessHours;
use App\Contracts\Access\AccessPresence;
use App\Contracts\Access\UnlockChanges;
use App\Contracts\Activity\ActivitySource;
use App\Contracts\Authorizer;
use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonReferenceHolder;
use App\Enums\Activity\ActivityType;
use App\Enums\SettingGroup;
use App\Jobs\Access\AnnounceEndedToolSessions;
use App\Jobs\Access\AnnounceUnlockChanges;
use App\Models\Access\AccessRecord;
use App\Models\Access\ToolSession;
use App\Services\Access\AccessCertificationReader;
use App\Services\Access\AccessCheck;
use App\Services\Access\AccessDecision;
use App\Services\Access\AccessRecordPresence;
use App\Services\Access\AccessRecords;
use App\Services\Access\AccessReferenceHolder;
use App\Services\Access\AgeLineTables;
use App\Services\Access\BuildingRoster;
use App\Services\Access\CredentialScan;
use App\Services\Access\ExteriorDoors;
use App\Services\Access\PlaceAgeLines;
use App\Services\Access\PlaceRequirements;
use App\Services\Access\PresencePhotoPathResolver;
use App\Services\Access\RosterPhotos;
use App\Services\Access\ScanActivitySource;
use App\Services\Access\ToolSessionActivitySource;
use App\Services\Access\ToolSessionAnnouncements;
use App\Services\Access\ToolSessionPathResolver;
use App\Services\Access\ToolSessionResources;
use App\Services\Access\ToolSessions;
use App\Services\Access\ToolSessionsTable;
use App\Services\Access\UnlockAnnouncements;
use App\Services\Access\UnlockMoments;
use App\Services\Activity\ActivitySources;
use App\Services\Areas\AreaAccessHours;
use App\Services\Audit\AuditRecordNames;
use App\Support\Access\AccessSettings;
use App\Support\Api\Caller;
use App\Support\Api\PathRecords;
use App\Support\People\PersonReferenceHolders;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;
use Psr\Clock\ClockInterface;

/**
 * The access part (docs/design.md ACC-1, ACC-2, ACC-8, ACC-13): the one decider, the access check and
 * its record, each made by the container as it is asked for, none keeping state. It gives the decider
 * which doors are outside doors, what it reads of certifications ({@see AccessCertificationReader}) and
 * of age lines ({@see PlaceAgeLines}), the hours of areas ({@see AreaAccessHours}), and who is present ({@see AccessRecordPresence}), declares how long a
 * guardian's scan counts as their being present, how long a person stays on the roster of who is in the
 * building, from when imported members are asked for the agreements, and the longest a session keeps a door unlocked ({@see AccessSettings}), registers its holder of references to people for a merge, and gives the scan
 * lines and the tool session lines of a person's activity, and resolves a tool session named in a path. It schedules the job that
 * announces, every minute, the end of each tool session whose limit passed with no end heard ({@see AnnounceEndedToolSessions}),
 * and queues the moments a door or a tool begins or stops being kept unlocked ({@see AnnounceUnlockChanges}). The types of
 * credential add their resolvers to the registry from their own parts; this part adds none.
 */
final class AccessServiceProvider extends ServiceProvider
{
    /**
     * Bind which doors are outside doors, what the decider reads of certifications, of age lines and of areas' hours, the
     * one answers of whether the age lines' tables and the tool sessions' table are there yet, and the
     * one function of who is present.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(AccessDoors::class, ExteriorDoors::class);
        $this->app->singleton(AccessCertifications::class, AccessCertificationReader::class);
        $this->app->singleton(AccessAgeLines::class, PlaceAgeLines::class);
        $this->app->singleton(AccessHours::class, AreaAccessHours::class);
        $this->app->singleton(AgeLineTables::class);
        $this->app->singleton(ToolSessionsTable::class);
        $this->app->singleton(AccessPresence::class, AccessRecordPresence::class);
        $this->app->singleton(UnlockChanges::class, UnlockAnnouncements::class);
        $this->app->singleton(AccessCertificationReader::class);
        $this->app->singleton(AccessCheck::class);
        $this->app->singleton(AccessDecision::class);
        $this->app->singleton(AccessRecordPresence::class);
        $this->app->singleton(AccessRecords::class);
        $this->app->singleton(AccessReferenceHolder::class);
        $this->app->singleton(BuildingRoster::class);
        $this->app->singleton(CredentialScan::class);
        $this->app->singleton(ExteriorDoors::class);
        $this->app->singleton(PlaceAgeLines::class);
        $this->app->singleton(PlaceRequirements::class);
        $this->app->singleton(PresencePhotoPathResolver::class);
        $this->app->singleton(RosterPhotos::class);
        $this->app->singleton(ToolSessionAnnouncements::class);
        $this->app->singleton(ToolSessionResources::class);
        $this->app->singleton(ToolSessionPathResolver::class);
        $this->app->singleton(ToolSessions::class);
        $this->app->singleton(UnlockAnnouncements::class);
        $this->app->singleton(UnlockMoments::class);
    }

    /**
     * Declare the settings, with their checks, register the holder of references to people, add the
     * activity sources of the scans and of the tool sessions, which ask the caller of the request they are
     * asked in, resolve a tool session named in a path, and schedule the job that announces the ends of
     * sessions past their limit every minute.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        $recordNames->addThroughParent(AccessRecord::class, ToolSession::class);
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (AccessSettings::declarations() as $declaration) {
            $settings->declare($declaration, SettingGroup::Access);
        }
        $checks = $this->app->make(SettingChecks::class);
        $checks->add(AccessSettings::GUARDIAN_PRESENCE_SECONDS, SettingChecks::between(AccessSettings::FEWEST_GUARDIAN_PRESENCE_SECONDS, AccessSettings::MOST_GUARDIAN_PRESENCE_SECONDS));
        $checks->add(AccessSettings::IMPORTED_MEMBERS_AGREEMENTS_ASKED_FROM, AccessSettings::importedAgreementsDayProblem(...));
        $checks->add(AccessSettings::BUILDING_PRESENCE_SECONDS, SettingChecks::between(AccessSettings::FEWEST_BUILDING_PRESENCE_SECONDS, AccessSettings::MOST_BUILDING_PRESENCE_SECONDS));
        $checks->add(AccessSettings::DOOR_UNLOCK_MAX_SECONDS, SettingChecks::atLeast(AccessSettings::FEWEST_DOOR_UNLOCK_MAX_SECONDS));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(AccessReferenceHolder::class));
        $this->app->make(ActivitySources::class)->add(ActivityType::Scan, fn (): ActivitySource => new ScanActivitySource(
            $this->app->make(AccessRecords::class),
            $this->app->make(Authorizer::class),
            fn (): Caller => Caller::of($this->app->make(Request::class)),
        ));
        $this->app->make(ActivitySources::class)->add(ActivityType::ToolSession, fn (): ActivitySource => new ToolSessionActivitySource(
            $this->app->make(AccessRecords::class),
            $this->app->make(ToolSessionsTable::class),
            $this->app->make(Authorizer::class),
            fn (): Caller => Caller::of($this->app->make(Request::class)),
            $this->app->make(ClockInterface::class),
        ));
        $this->app->make(PathRecords::class)->register('toolSessionId', fn (): PathRecordResolver => $this->app->make(ToolSessionPathResolver::class));
        $this->app->make(PathRecords::class)->register('presencePhotoId', fn (): PathRecordResolver => $this->app->make(PresencePhotoPathResolver::class));
        $this->app->make(SchedulableJobs::class)->register(AnnounceEndedToolSessions::class);
        $this->app->make(SchedulableJobs::class)->register(AnnounceUnlockChanges::class);
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(AnnounceEndedToolSessions::class)->name(AnnounceEndedToolSessions::key())->everyMinute();
            $schedule->job(AnnounceUnlockChanges::class)->name(AnnounceUnlockChanges::key())->everyMinute();
        });
    }
}
