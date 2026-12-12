<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\EventGround\ClassEnding;
use App\Contracts\EventGround\ClassTimes;
use App\Contracts\EventGround\MeetingRemoval;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Services\TimeEntries\TimeEntries;
use App\Services\TimeEntries\TimeEntriesTable;
use App\Services\TimeEntries\TimeEntryAnswers;
use App\Services\TimeEntries\TimeEntryClassEnding;
use App\Services\TimeEntries\TimeEntryMeetingRemoval;
use App\Services\TimeEntries\TimeEntryRecordAnswer;
use App\Services\TimeEntries\TimeEntryReferenceHolder;
use App\Services\TimeEntries\TimeEntrySeconds;
use App\Support\Api\PathRecords;
use App\Support\EventGround\ClassEndings;
use App\Support\People\PersonReferenceHolders;
use Illuminate\Support\ServiceProvider;

/**
 * When each instructor really started and stopped each meeting of a class (docs/design.md INS-1, INS-2,
 * POR-12): Start class, End class, the stops that submitting a class's attendance records, an admin's correction and a
 * class's list of them.
 *
 * It registers its holder of references to people for a merge, removes a meeting's entries before the
 * events part removes the meeting, and records the stops as the registrations part submits attendance. Its paths name a meeting and a person,
 * which the registrations and the people parts resolve.
 */
final class TimeEntriesServiceProvider extends ServiceProvider
{
    /**
     * Fulfil the events part's contracts for a meeting that is removed and for how long each instructor
     * of a class taught it.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(MeetingRemoval::class, TimeEntryMeetingRemoval::class);
        $this->app->singleton(TimeEntriesTable::class);
        $this->app->singleton(ClassTimes::class, TimeEntrySeconds::class);
        $this->app->singleton(TimeEntries::class);
        $this->app->singleton(TimeEntryAnswers::class);
        $this->app->singleton(TimeEntryClassEnding::class);
        $this->app->singleton(TimeEntryMeetingRemoval::class);
        $this->app->singleton(TimeEntryReferenceHolder::class);
        $this->app->singleton(TimeEntrySeconds::class);
        $this->app->singleton(TimeEntryRecordAnswer::class);
    }

    /**
     * Register the part's holder of references to people, and what it records as a class ends.
     */
    public function boot(): void
    {
        $this->app->make(ClassEndings::class)->register(fn (): ClassEnding => $this->app->make(TimeEntryClassEnding::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(TimeEntryReferenceHolder::class));
        $this->app->make(PathRecords::class)->registerResource(TimeEntryRecordAnswer::NAME, fn (): PathRecordResource => $this->app->make(TimeEntryRecordAnswer::class));
    }
}
