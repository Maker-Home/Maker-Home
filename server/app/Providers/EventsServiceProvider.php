<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\EventGround\AreaBook;
use App\Contracts\Events\Teaching;
use App\Contracts\Metrics\MetricSource;
use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Search\SearchSource;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\SearchGroup;
use App\Jobs\Events\RecordWhatClassesRanAt;
use App\Services\EventGround\EventAreas;
use App\Services\Events\ClassScheduledNotice;
use App\Services\Events\EventInstructorReferenceHolder;
use App\Services\Events\EventInstructors;
use App\Services\Events\EventMetrics;
use App\Services\Events\EventPathResolver;
use App\Services\Events\EventsSearchSource;
use App\Services\Metrics\MetricSources;
use App\Support\Api\PathRecords;
use App\Support\Events\EventsSettings;
use App\Support\Events\RosterTypes;
use App\Support\Events\SeatsTaken;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\People\PersonReferenceHolders;
use App\Support\Registrations\RegistrationSettings;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\Search\SearchSources;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * The events part and the calendar (docs/design.md section 11.1, EVT-25, EVT-26): events, their meetings,
 * age lines and categories, and the public calendar of them.
 *
 * It keeps the one registry of what takes an event's seats ({@see SeatsTaken}), to which the later slices
 * add their counters; reads the areas events are held in through {@see EventAreas}; declares the setting
 * at which seats stand as few; resolves the path parameter `eventId`; and schedules, hourly, the job that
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
    }

    /**
     * Declare the settings, the path parameter and the notice, offer the events to search, add the metric
     * of the seats filled this week, and schedule the record of what classes ran at.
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

        $this->app->make(PathRecords::class)->register('eventId', fn (): PathRecordResolver => $this->app->make(EventPathResolver::class));
        $this->app->make(SearchSources::class)->add(SearchGroup::Events, fn (): SearchSource => $this->app->make(EventsSearchSource::class));
        $this->app->make(MetricSources::class)->add(fn (): MetricSource => $this->app->make(EventMetrics::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(EventInstructorReferenceHolder::class));

        $this->app->make(NotificationCatalogue::class)->declare(ClassScheduledNotice::entry());

        $this->app->make(SchedulableJobs::class)->register(RecordWhatClassesRanAt::class);
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(RecordWhatClassesRanAt::class)->name(RecordWhatClassesRanAt::key())->hourly();
        });
    }
}
