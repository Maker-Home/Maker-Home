<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Access\AccessUnlocks;
use App\Contracts\Events\AreaRepository;
use App\Contracts\Events\ComingEventCounts;
use App\Contracts\Events\Teaching;
use App\Contracts\HookAnnouncer;
use App\Contracts\Includes\RecordInclude;
use App\Contracts\Metrics\MetricSource;
use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Search\SearchSource;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\Courses\CourseInclude;
use App\Jobs\Events\MakeRecurringEvents;
use App\Jobs\Events\RecordWhatClassesRanAt;
use App\Models\Events\Event;
use App\Models\Events\EventLink;
use App\Models\Events\PricingLevel;
use App\Services\Audit\AuditRecordNames;
use App\Services\Courses\CoursePictures;
use App\Services\Events\AgeLineCheck;
use App\Services\Events\AreaBusyTimes;
use App\Services\Events\ClassRecords;
use App\Services\Events\ClassScheduledNotice;
use App\Services\Events\ClassScheduling;
use App\Services\Events\CourseEventsInclude;
use App\Services\Events\EarlyStarts;
use App\Services\Events\EventAccessPlaces;
use App\Services\Events\EventAgreements;
use App\Services\Events\EventAreas;
use App\Services\Events\EventAudiences;
use App\Services\Events\EventDays;
use App\Services\Events\EventInstructorReferenceHolder;
use App\Services\Events\EventInstructors;
use App\Services\Events\EventLinks;
use App\Services\Events\EventLists;
use App\Services\Events\EventMessageNotices;
use App\Services\Events\EventMetrics;
use App\Services\Events\EventPathResolver;
use App\Services\Events\EventPicturePathResolver;
use App\Services\Events\EventPictures;
use App\Services\Events\EventPicturesTable;
use App\Services\Events\EventRanges;
use App\Services\Events\EventReadResources;
use App\Services\Events\EventRecordResource;
use App\Services\Events\EventRegistrantMessages;
use App\Services\Events\EventRepeats;
use App\Services\Events\EventRepository;
use App\Services\Events\EventResources;
use App\Services\Events\EventRules;
use App\Services\Events\EventSeats;
use App\Services\Events\EventsSearchSource;
use App\Services\Events\EventTaxClasses;
use App\Services\Events\EventTermsReader;
use App\Services\Events\EventUnlocks;
use App\Services\Events\Practice\PracticeAnswerer;
use App\Services\Events\Practice\PracticeAuthorization;
use App\Services\Events\Practice\PracticeClasses;
use App\Services\Events\Practice\PracticePermissions;
use App\Services\Events\Practice\PracticePhotoFiles;
use App\Services\Events\Practice\PracticeResources;
use App\Services\Events\Practice\PracticeState;
use App\Services\Events\Practice\PracticeWriter;
use App\Services\Events\PricingLevels;
use App\Services\Events\WaitlistModes;
use App\Services\Files\StoredFiles;
use App\Services\Includes\RecordIncludes;
use App\Services\Metrics\MetricSources;
use App\Services\Permissions\MentionPhotos;
use App\Services\Permissions\PersonMentions;
use App\Services\Scheduling\ScheduledJobEvents;
use App\Support\Api\NoFieldsShownByRole;
use App\Support\Api\PathRecords;
use App\Support\Api\RecordTag;
use App\Support\Api\ResourceFieldCatalogue;
use App\Support\Api\ResponseWriter;
use App\Support\Api\VisibleClasses;
use App\Support\Events\EventsForMembers;
use App\Support\Events\EventsSettings;
use App\Support\Events\RosterTypes;
use App\Support\Events\SeatsTaken;
use App\Support\Files\FilePurposes;
use App\Support\Files\PictureUrls;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\People\PersonReferenceHolders;
use App\Support\Registrations\RegistrationSettings;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\Search\SearchSources;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\ServiceProvider;

/**
 * The events part and the calendar (docs/design.md section 11.1, EVT-25, EVT-26): events, the areas they book,
 * their age lines and categories, and the public calendar of them.
 *
 * It keeps the one registry of what takes an event's seats ({@see SeatsTaken}), to which the later slices
 * add their counters; reads the areas events are held in through {@see EventAreas}; declares the setting
 * at which seats stand as few; resolves the path parameters `eventId`, with the event's answer for the
 * check of a write's `If-Match` ({@see EventRecordResource}), and `eventPictureId`, and declares the purpose
 * an event's picture is kept under ({@see EventPictures}); and schedules, hourly, the job that
 * records what each class that is over ran at ({@see RecordWhatClassesRanAt}), and, daily at midnight where
 * the organization is, the job that makes the next events of each recurrence that never ends
 * ({@see MakeRecurringEvents}). Who teaches an event names
 * a person, so it registers that holder of references to people, and answers whether a person teaches now
 * ({@see Teaching}). It answers the access part the spans a door is kept unlocked by itself for
 * ({@see AccessUnlocks}). It declares the notice to the events role of a class an instructor scheduled
 * ({@see ClassScheduledNotice}). It counts for the categories part the coming events that name each
 * category ({@see ComingEventCounts}).
 */
final class EventsServiceProvider extends ServiceProvider
{
    /**
     * Keep one registry of what takes a seat, read the areas events are held in, answer who teaches, and
     * answer the spans a door is kept unlocked for.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(SeatsTaken::class);
        $this->app->singleton(RosterTypes::class);
        $this->app->singleton(AreaRepository::class, EventAreas::class);
        $this->app->singleton(ComingEventCounts::class, EventLists::class);
        $this->app->singleton(AccessUnlocks::class, EventUnlocks::class);
        $this->app->singleton(Teaching::class, EventInstructors::class);
        $this->app->singleton(EventPicturesTable::class);
        // Makes the file store only when a file is asked for, so a part that takes it as it is made never
        // makes the store early.
        $this->app->singleton(EventPictures::class, static fn (Application $app): EventPictures => new EventPictures(
            static fn (): StoredFiles => $app->make(StoredFiles::class),
            $app->make(ConnectionResolverInterface::class),
            $app->make(HookAnnouncer::class),
            $app->make(EventPicturesTable::class),
            $app->make(CoursePictures::class),
        ));
        $this->app->singleton(AreaBusyTimes::class);
        $this->app->singleton(ClassRecords::class);
        $this->app->singleton(ClassScheduledNotice::class);
        $this->app->singleton(ClassScheduling::class);
        $this->app->singleton(CourseEventsInclude::class);
        $this->app->singleton(EarlyStarts::class);
        $this->app->singleton(EventResources::class);
        $this->app->singleton(EventAudiences::class);
        $this->app->singleton(EventRepository::class);
        $this->app->singleton(EventDays::class);
        $this->app->singleton(EventInstructorReferenceHolder::class);
        $this->app->singleton(EventInstructors::class);
        $this->app->singleton(EventLinks::class);
        $this->app->singleton(EventLists::class);
        $this->app->singleton(EventMetrics::class);
        $this->app->singleton(EventPathResolver::class);
        $this->app->singleton(EventPicturePathResolver::class);
        $this->app->singleton(EventRanges::class);
        $this->app->singleton(EventReadResources::class);
        $this->app->singleton(EventRegistrantMessages::class);
        $this->app->singleton(EventMessageNotices::class);
        $this->app->singleton(EventRepeats::class);
        $this->app->singleton(EventRules::class);
        $this->app->singleton(EventSeats::class);
        $this->app->singleton(EventTaxClasses::class);
        $this->app->singleton(EventUnlocks::class);
        $this->app->singleton(EventsForMembers::class);
        $this->app->singleton(EventsSearchSource::class);
        $this->app->singleton(PricingLevels::class);
        $this->app->singleton(AgeLineCheck::class);
        $this->app->singleton(EventAccessPlaces::class);
        $this->app->singleton(EventAgreements::class);
        $this->app->singleton(EventAreas::class);
        $this->app->singleton(EventTermsReader::class);
        $this->app->singleton(WaitlistModes::class);
        $this->app->singleton(EventRecordResource::class);
        // The practice class (EVT-48): who reaches it, what was pressed, its records, its writer and its answers.
        $this->app->singleton(PracticeAuthorization::class);
        $this->app->singleton(PracticeState::class);
        $this->app->singleton(PracticeResources::class);
        $this->app->singleton(PracticePermissions::class);
        $this->app->singleton(PracticePhotoFiles::class);
        // The practice class's own answer writer, asking the permission function as the practice class's records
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
        $this->app->singleton(PracticeClasses::class);
    }

    /**
     * Declare the settings, the path parameters, the pictures' purpose and the notice, offer the events to search, add the metric
     * of the seats filled this week, and schedule the record of what classes ran at and the making of the
     * next events of recurrences that never end.
     */
    public function boot(): void
    {
        $this->app->make(AuditRecordNames::class)->add(EventLink::class, PricingLevel::class);
        // An event is named by its title, which a class reads from its course until it is recorded.
        $this->app->make(AuditRecordNames::class)->addNamedBy(Event::class, function (array $events): array {
            /** @var list<Event> $events */
            $rules = $this->app->make(EventRules::class)->of($events);

            return array_combine(array_map(static fn (Event $event): string => $event->public_id, $events), array_map(static fn (Event $event): string => $rules[$event->id]->title, $events));
        });
        $this->app->make(RecordIncludes::class)->add(CourseInclude::Events, fn (): RecordInclude => $this->app->make(CourseEventsInclude::class));
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (EventsSettings::declarations() as $declaration) {
            $settings->declare($declaration);
        }
        $checks = $this->app->make(SettingChecks::class);
        $checks->add(EventsSettings::FEW_SEATS, SettingChecks::atLeast(1));
        $checks->add(EventsSettings::EARLY_CHECK_IN_MINUTES, SettingChecks::atLeast(1));
        // Checked against the days attendance is due as stored, under one lock both writers take first.
        $checks->add(EventsSettings::INSTRUCTOR_DAYS_AFTER_END, fn (string|int|bool|array $value): ?string => EventsSettings::instructorDaysProblem($value, fn (): int => $this->app->make(SettingsReader::class)->storedInteger(RegistrationSettings::ATTENDANCE_DUE_DAYS)));
        $checks->lockFirst(EventsSettings::INSTRUCTOR_DAYS_AFTER_END, EventsSettings::ATTENDANCE_DAYS_LOCK);
        $checks->add(EventsSettings::RECURRENCE_DAYS_AHEAD, SettingChecks::between(EventsSettings::FEWEST_RECURRENCE_DAYS_AHEAD, EventsSettings::MOST_RECURRENCE_DAYS_AHEAD));

        $paths = $this->app->make(PathRecords::class);
        $paths->register(EventRecordResource::PARAMETER, fn (): PathRecordResolver => $this->app->make(EventPathResolver::class));
        $paths->registerResource(EventRecordResource::PARAMETER, fn (): PathRecordResource => $this->app->make(EventRecordResource::class));
        $paths->register('eventPictureId', fn (): PathRecordResolver => $this->app->make(EventPicturePathResolver::class));
        $this->app->make(FilePurposes::class)->declare(EventPictures::purpose());
        $this->app->make(SearchSources::class)->add(SearchGroup::Events, fn (): SearchSource => $this->app->make(EventsSearchSource::class));
        $this->app->make(MetricSources::class)->add(fn (): MetricSource => $this->app->make(EventMetrics::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(EventInstructorReferenceHolder::class));

        $this->app->make(NotificationCatalogue::class)->declare(ClassScheduledNotice::entry());
        $this->app->make(NotificationCatalogue::class)->declare(EventMessageNotices::entry());

        $this->app->make(SchedulableJobs::class)->register(RecordWhatClassesRanAt::class);
        $this->app->make(SchedulableJobs::class)->register(MakeRecurringEvents::class);
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->job(RecordWhatClassesRanAt::class)->name(RecordWhatClassesRanAt::key())->hourly();
            $schedule->job(MakeRecurringEvents::class)->name(MakeRecurringEvents::key())->daily()
                ->timezone($this->app->make(ScheduledJobEvents::class)->organizationTimeZone());
        });
    }
}
