<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Includes\RecordInclude;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Sessions\RecordedTimesRemoval;
use App\Contracts\Sessions\SessionEnding;
use App\Contracts\Sessions\TaughtTimes;
use App\Enums\Sessions\SessionInclude;
use App\Models\TimeEntries\TimeEntry;
use App\Services\Audit\AuditRecordNames;
use App\Services\Includes\RecordIncludes;
use App\Services\TimeEntries\SessionTimeEntriesInclude;
use App\Services\TimeEntries\TimeEntries;
use App\Services\TimeEntries\TimeEntriesTable;
use App\Services\TimeEntries\TimeEntryRecordResource;
use App\Services\TimeEntries\TimeEntryReferenceHolder;
use App\Services\TimeEntries\TimeEntryRemoval;
use App\Services\TimeEntries\TimeEntryResources;
use App\Services\TimeEntries\TimeEntrySeconds;
use App\Services\TimeEntries\TimeEntrySessionEnding;
use App\Support\Api\PathRecords;
use App\Support\People\PersonReferenceHolders;
use App\Support\Sessions\SessionEndings;
use Illuminate\Support\ServiceProvider;

/**
 * When each instructor really started and stopped a class (docs/design.md INS-1, INS-2,
 * POR-12): Start session, End session, the stops that submitting a session's attendance records, an admin's correction and a
 * class's list of them.
 *
 * It registers its holder of references to people for a merge, removes a class's entries before the
 * events part gives it another start, and records the stops as the registrations part submits attendance. Its paths name a session and a person,
 * which the sessions and the people parts resolve.
 */
final class TimeEntriesServiceProvider extends ServiceProvider
{
    /**
     * Fulfil the events part's contracts for a class given another start and for how long each instructor
     * of a class taught it.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(RecordedTimesRemoval::class, TimeEntryRemoval::class);
        $this->app->singleton(TimeEntriesTable::class);
        $this->app->singleton(TaughtTimes::class, TimeEntrySeconds::class);
        $this->app->singleton(TimeEntries::class);
        $this->app->singleton(TimeEntryResources::class);
        $this->app->singleton(TimeEntrySessionEnding::class);
        $this->app->singleton(TimeEntryRemoval::class);
        $this->app->singleton(TimeEntryReferenceHolder::class);
        $this->app->singleton(TimeEntrySeconds::class);
        $this->app->singleton(SessionTimeEntriesInclude::class);
        $this->app->singleton(TimeEntryRecordResource::class);
    }

    /**
     * Register the part's holder of references to people, what it records as a session ends, and its include of the read of a session.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        // A time entry is named by its person and its session.
        $recordNames->addNamedBy(TimeEntry::class, $recordNames->joining(TimeEntry::class, 'person_id', ' for ', 'session_id'));
        $this->app->make(SessionEndings::class)->register(fn (): SessionEnding => $this->app->make(TimeEntrySessionEnding::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(TimeEntryReferenceHolder::class));
        $this->app->make(PathRecords::class)->registerResource(TimeEntryRecordResource::NAME, fn (): PathRecordResource => $this->app->make(TimeEntryRecordResource::class));
        $this->app->make(RecordIncludes::class)->add(SessionInclude::TimeEntries, fn (): RecordInclude => $this->app->make(SessionTimeEntriesInclude::class));
    }
}
