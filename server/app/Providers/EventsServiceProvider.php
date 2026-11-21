<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\EventGround\AreaBook;
use App\Contracts\Events\Teaching;
use App\Contracts\HookAnnouncer;
use App\Contracts\Metrics\MetricSource;
use App\Contracts\PathRecordAnswer;
use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Queues\LeavingSource;
use App\Contracts\Search\SearchSource;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\Queues\HeldType;
use App\Jobs\Events\RecordWhatClassesRanAt;
use App\Services\Courses\CoursePictures;
use App\Services\EventGround\EventAreas;
use App\Services\Events\ClassScheduledNotice;
use App\Services\Events\EventInstructorReferenceHolder;
use App\Services\Events\EventInstructors;
use App\Services\Events\EventMetrics;
use App\Services\Events\EventPathResolver;
use App\Services\Events\EventPicturePathResolver;
use App\Services\Events\EventPictures;
use App\Services\Events\EventPicturesTable;
use App\Services\Events\EventRecordAnswer;
use App\Services\Events\EventsSearchSource;
use App\Services\Events\LeavingInstructorDuties;
use App\Services\Files\StoredFiles;
use App\Services\Metrics\MetricSources;
use App\Services\Queues\Facts\LeavingSources;
use App\Support\Api\PathRecords;
use App\Support\Events\EventsSettings;
use App\Support\Events\RosterTypes;
use App\Support\Events\SeatsTaken;
use App\Support\Files\FilePurposes;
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
 * The events part and the calendar (docs/design.md section 11.1, EVT-25, EVT-26): events, their meetings,
 * age lines and categories, and the public calendar of them.
 *
 * It keeps the one registry of what takes an event's seats ({@see SeatsTaken}), to which the later slices
 * add their counters; reads the areas events are held in through {@see EventAreas}; declares the setting
 * at which seats stand as few; resolves the path parameters `eventId`, with the event's answer for the
 * check of a write's `If-Match` ({@see EventRecordAnswer}), and `eventPictureId`, and declares the purpose
 * an event's picture is kept under ({@see EventPictures}); and schedules, hourly, the job that
 * records what each class that is over ran at ({@see RecordWhatClassesRanAt}). Who teaches an event names
 * a person, so it registers that holder of references to people, and answers whether a person teaches now
 * ({@see Teaching}). It declares the notice to the events role of a class an instructor scheduled
 * ({@see ClassScheduledNotice}).
 */
final class EventsServiceProvider extends ServiceProvider
{
    /**
     * Keep one registry of what takes a seat, read the areas events are held in, and answer who teaches.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(SeatsTaken::class);
        $this->app->singleton(RosterTypes::class);
        $this->app->singleton(AreaBook::class, EventAreas::class);
        $this->app->singleton(Teaching::class, EventInstructors::class);
        $this->app->singleton(EventPicturesTable::class);
        // Makes the file store only when a file is asked for, so a part that takes it as it is made never
        // makes the store early.
        $this->app->bind(EventPictures::class, static fn (Application $app): EventPictures => new EventPictures(
            static fn (): StoredFiles => $app->make(StoredFiles::class),
            $app->make(ConnectionResolverInterface::class),
            $app->make(HookAnnouncer::class),
            $app->make(EventPicturesTable::class),
            $app->make(CoursePictures::class),
        ));
    }

    /**
     * Declare the settings, the path parameters, the pictures' purpose and the notice, offer the events to search, add the metric
     * of the seats filled this week, count the coming events a leaving person teaches, and schedule the record of what classes ran at.
     */
    public function boot(): void
    {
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

        $paths = $this->app->make(PathRecords::class);
        $paths->register(EventRecordAnswer::PARAMETER, fn (): PathRecordResolver => $this->app->make(EventPathResolver::class));
        $paths->registerAnswer(EventRecordAnswer::PARAMETER, fn (): PathRecordAnswer => $this->app->make(EventRecordAnswer::class));
        $paths->register('eventPictureId', fn (): PathRecordResolver => $this->app->make(EventPicturePathResolver::class));
        $this->app->make(FilePurposes::class)->declare(EventPictures::purpose());
        $this->app->make(SearchSources::class)->add(SearchGroup::Events, fn (): SearchSource => $this->app->make(EventsSearchSource::class));
        $this->app->make(MetricSources::class)->add(fn (): MetricSource => $this->app->make(EventMetrics::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(EventInstructorReferenceHolder::class));
        $this->app->make(LeavingSources::class)->add(HeldType::InstructorDuty, fn (): LeavingSource => $this->app->make(LeavingInstructorDuties::class));

        $this->app->make(NotificationCatalogue::class)->declare(ClassScheduledNotice::entry());

        $this->app->make(SchedulableJobs::class)->register(RecordWhatClassesRanAt::class);
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(RecordWhatClassesRanAt::class)->name(RecordWhatClassesRanAt::key())->hourly();
        });
    }
}
