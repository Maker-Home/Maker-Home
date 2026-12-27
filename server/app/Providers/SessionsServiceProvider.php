<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Access\AccessUnlocks;
use App\Contracts\Includes\RecordInclude;
use App\Contracts\Metrics\MetricSource;
use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Search\SearchSource;
use App\Contracts\Sessions\AreaRepository;
use App\Contracts\Sessions\ComingSessionCounts;
use App\Contracts\Sessions\Teaching;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\Programs\ProgramInclude;
use App\Enums\Sessions\SessionInclude;
use App\Enums\SettingGroup;
use App\Jobs\Sessions\MakeRecurringSessions;
use App\Jobs\Sessions\RecordWhatSessionsRanAt;
use App\Models\Sessions\PricingLevel;
use App\Models\Sessions\Session;
use App\Models\Sessions\SessionAccessArea;
use App\Models\Sessions\SessionAccessTool;
use App\Models\Sessions\SessionArea;
use App\Models\Sessions\SessionInstructor;
use App\Models\Sessions\SessionLink;
use App\Services\Audit\AuditRecordNames;
use App\Services\Includes\RecordIncludes;
use App\Services\Metrics\MetricSources;
use App\Services\Permissions\MentionPhotos;
use App\Services\Permissions\PersonMentions;
use App\Services\Scheduling\ScheduledJobEvents;
use App\Services\Sessions\AgeLineCheck;
use App\Services\Sessions\AreaBusyTimes;
use App\Services\Sessions\EarlyStarts;
use App\Services\Sessions\Practice\PracticeAnswerer;
use App\Services\Sessions\Practice\PracticeAuthorization;
use App\Services\Sessions\Practice\PracticePermissions;
use App\Services\Sessions\Practice\PracticePhotoFiles;
use App\Services\Sessions\Practice\PracticeResources;
use App\Services\Sessions\Practice\PracticeSessions;
use App\Services\Sessions\Practice\PracticeState;
use App\Services\Sessions\Practice\PracticeWriter;
use App\Services\Sessions\PricingLevels;
use App\Services\Sessions\ProgramAudiences;
use App\Services\Sessions\ProgramSessionsInclude;
use App\Services\Sessions\SessionAccessPlaces;
use App\Services\Sessions\SessionAgreements;
use App\Services\Sessions\SessionAgreementsInclude;
use App\Services\Sessions\SessionAreas;
use App\Services\Sessions\SessionDays;
use App\Services\Sessions\SessionInstructorReferenceHolder;
use App\Services\Sessions\SessionInstructors;
use App\Services\Sessions\SessionLinks;
use App\Services\Sessions\SessionLists;
use App\Services\Sessions\SessionMessageNotices;
use App\Services\Sessions\SessionMetrics;
use App\Services\Sessions\SessionPathResolver;
use App\Services\Sessions\SessionRanges;
use App\Services\Sessions\SessionReadResources;
use App\Services\Sessions\SessionRecordResource;
use App\Services\Sessions\SessionRecords;
use App\Services\Sessions\SessionRegistrantMessages;
use App\Services\Sessions\SessionRepeats;
use App\Services\Sessions\SessionRepository;
use App\Services\Sessions\SessionResources;
use App\Services\Sessions\SessionRules;
use App\Services\Sessions\SessionScheduledNotice;
use App\Services\Sessions\SessionScheduling;
use App\Services\Sessions\SessionSeats;
use App\Services\Sessions\SessionsSearchSource;
use App\Services\Sessions\SessionTermsReader;
use App\Services\Sessions\SessionUnlocks;
use App\Services\Sessions\WaitlistModes;
use App\Support\Api\NoFieldsShownByRole;
use App\Support\Api\PathRecords;
use App\Support\Api\RecordTag;
use App\Support\Api\ResourceFieldCatalogue;
use App\Support\Api\ResponseWriter;
use App\Support\Api\VisibleClasses;
use App\Support\Files\PictureUrls;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\People\PersonReferenceHolders;
use App\Support\Registrations\RegistrationSettings;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\Search\SearchSources;
use App\Support\Sessions\RosterTypes;
use App\Support\Sessions\SeatsTaken;
use App\Support\Sessions\SessionSettings;
use App\Support\Sessions\SessionsForMembers;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * The events part and the calendar (EVT-25, EVT-26): sessions, the areas they book, their age lines and
 * categories, and the public calendar of them.
 *
 * {@see SeatsTaken} is the one registry of what takes a session's seats, to which other parts add their
 * counters. The setting says at which seats stand as few. What each class that is over ran at is
 * recorded hourly ({@see RecordWhatSessionsRanAt}), and the next sessions of each recurrence that never
 * ends are made daily at midnight where the organization is ({@see MakeRecurringSessions}). The access
 * part reads the spans a door is kept unlocked by itself for ({@see AccessUnlocks}), the categories part
 * the count of coming sessions that name each category ({@see ComingSessionCounts}), and whoever asks
 * whether a person teaches now reads {@see Teaching}.
 */
final class SessionsServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's services once, and what other parts read of sessions.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(SeatsTaken::class);
        $this->app->singleton(RosterTypes::class);
        $this->app->singleton(AreaRepository::class, SessionAreas::class);
        $this->app->singleton(ComingSessionCounts::class, SessionLists::class);
        $this->app->singleton(AccessUnlocks::class, SessionUnlocks::class);
        $this->app->singleton(Teaching::class, SessionInstructors::class);
        $this->app->singleton(AreaBusyTimes::class);
        $this->app->singleton(SessionRecords::class);
        $this->app->singleton(SessionScheduledNotice::class);
        $this->app->singleton(SessionScheduling::class);
        $this->app->singleton(ProgramSessionsInclude::class);
        $this->app->singleton(SessionAgreementsInclude::class);
        $this->app->singleton(EarlyStarts::class);
        $this->app->singleton(SessionResources::class);
        $this->app->singleton(ProgramAudiences::class);
        $this->app->singleton(SessionRepository::class);
        $this->app->singleton(SessionDays::class);
        $this->app->singleton(SessionInstructorReferenceHolder::class);
        $this->app->singleton(SessionInstructors::class);
        $this->app->singleton(SessionLinks::class);
        $this->app->singleton(SessionLists::class);
        $this->app->singleton(SessionMetrics::class);
        $this->app->singleton(SessionPathResolver::class);
        $this->app->singleton(SessionRanges::class);
        $this->app->singleton(SessionReadResources::class);
        $this->app->singleton(SessionRegistrantMessages::class);
        $this->app->singleton(SessionMessageNotices::class);
        $this->app->singleton(SessionRepeats::class);
        $this->app->singleton(SessionRules::class);
        $this->app->singleton(SessionSeats::class);
        $this->app->singleton(SessionUnlocks::class);
        $this->app->singleton(SessionsForMembers::class);
        $this->app->singleton(SessionsSearchSource::class);
        $this->app->singleton(PricingLevels::class);
        $this->app->singleton(AgeLineCheck::class);
        $this->app->singleton(SessionAccessPlaces::class);
        $this->app->singleton(SessionAgreements::class);
        $this->app->singleton(SessionAreas::class);
        $this->app->singleton(SessionTermsReader::class);
        $this->app->singleton(WaitlistModes::class);
        $this->app->singleton(SessionRecordResource::class);
        // The practice session (EVT-48): who reaches it, what was pressed, its records, its writer and its answers.
        $this->app->singleton(PracticeAuthorization::class);
        $this->app->singleton(PracticeState::class);
        $this->app->singleton(PracticeResources::class);
        $this->app->singleton(PracticePermissions::class);
        $this->app->singleton(PracticePhotoFiles::class);
        // The practice session's own answer writer, asking the permission function as the practice session's records
        // are asked, with what it has seen and the photos it read of its own.
        $this->app->singleton(PracticeWriter::class, static function (Application $app): PracticeWriter {
            $permissions = $app->make(PracticePermissions::class);
            $seen = new VisibleClasses;

            return new PracticeWriter(new ResponseWriter(
                $permissions,
                new NoFieldsShownByRole,
                $app->make(ResourceFieldCatalogue::class),
                $seen,
                $app->make(RecordTag::class),
                null,
                new PersonMentions($permissions, $seen),
                new MentionPhotos($permissions, $seen, $app->make(PracticePhotoFiles::class), $app->make(PictureUrls::class), $permissions),
            ));
        });
        $this->app->singleton(PracticeAnswerer::class);
        $this->app->singleton(PracticeSessions::class);
    }

    /**
     * Declare the settings with their checks, and join the registries the part takes part in.
     */
    public function boot(): void
    {
        $this->app->make(AuditRecordNames::class)->add(SessionLink::class, PricingLevel::class);
        $this->app->make(AuditRecordNames::class)->addThroughParent(SessionInstructor::class, SessionArea::class, SessionAccessArea::class, SessionAccessTool::class);
        // An event is named by its title, which a class reads from its program until it is recorded.
        $this->app->make(AuditRecordNames::class)->addNamedBy(Session::class, function (array $sessions): array {
            /** @var list<Session> $sessions */
            $rules = $this->app->make(SessionRules::class)->of($sessions);

            return array_combine(array_map(static fn (Session $session): string => $session->public_id, $sessions), array_map(static fn (Session $session): string => $rules[$session->id]->title, $sessions));
        });
        $this->app->make(RecordIncludes::class)->add(ProgramInclude::Sessions, fn (): RecordInclude => $this->app->make(ProgramSessionsInclude::class));
        $this->app->make(RecordIncludes::class)->add(SessionInclude::Agreements, fn (): RecordInclude => $this->app->make(SessionAgreementsInclude::class));
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (SessionSettings::declarations() as $declaration) {
            $settings->declare($declaration, SettingGroup::Programs);
        }
        $checks = $this->app->make(SettingChecks::class);
        $checks->add(SessionSettings::FEW_SEATS, SettingChecks::atLeast(1));
        $checks->add(SessionSettings::EARLY_CHECK_IN_MINUTES, SettingChecks::atLeast(1));
        // Checked against the days attendance is due as stored, under one lock both writers take first.
        $checks->add(SessionSettings::INSTRUCTOR_DAYS_AFTER_END, fn (string|int|bool|array $value): ?string => SessionSettings::instructorDaysProblem($value, fn (): int => $this->app->make(SettingsReader::class)->storedInteger(RegistrationSettings::ATTENDANCE_DUE_DAYS)));
        $checks->lockFirst(SessionSettings::INSTRUCTOR_DAYS_AFTER_END, SessionSettings::ATTENDANCE_DAYS_LOCK);
        $checks->add(SessionSettings::RECURRENCE_DAYS_AHEAD, SettingChecks::between(SessionSettings::FEWEST_RECURRENCE_DAYS_AHEAD, SessionSettings::MOST_RECURRENCE_DAYS_AHEAD));

        $paths = $this->app->make(PathRecords::class);
        $paths->register(SessionRecordResource::PARAMETER, fn (): PathRecordResolver => $this->app->make(SessionPathResolver::class));
        $paths->registerResource(SessionRecordResource::PARAMETER, fn (): PathRecordResource => $this->app->make(SessionRecordResource::class));
        $this->app->make(SearchSources::class)->add(SearchGroup::Sessions, fn (): SearchSource => $this->app->make(SessionsSearchSource::class));
        $this->app->make(MetricSources::class)->add(fn (): MetricSource => $this->app->make(SessionMetrics::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(SessionInstructorReferenceHolder::class));

        $this->app->make(NotificationCatalogue::class)->declare(SessionScheduledNotice::entry());
        $this->app->make(NotificationCatalogue::class)->declare(SessionMessageNotices::entry());

        $this->app->make(SchedulableJobs::class)->register(RecordWhatSessionsRanAt::class);
        $this->app->make(SchedulableJobs::class)->register(MakeRecurringSessions::class);
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->job(RecordWhatSessionsRanAt::class)->name(RecordWhatSessionsRanAt::key())->hourly();
            $schedule->job(MakeRecurringSessions::class)->name(MakeRecurringSessions::key())->daily()
                ->timezone($this->app->make(ScheduledJobEvents::class)->organizationTimeZone());
        });
    }
}
