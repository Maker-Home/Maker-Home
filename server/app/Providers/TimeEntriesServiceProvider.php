<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Events\ClassEnding;
use App\Contracts\Events\ClassTimes;
use App\Contracts\Events\RecordedTimesRemoval;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Services\TimeEntries\TimeEntries;
use App\Services\TimeEntries\TimeEntriesTable;
use App\Services\TimeEntries\TimeEntryClassEnding;
use App\Services\TimeEntries\TimeEntryRecordResource;
use App\Services\TimeEntries\TimeEntryReferenceHolder;
use App\Services\TimeEntries\TimeEntryRemoval;
use App\Services\TimeEntries\TimeEntryResources;
use App\Services\TimeEntries\TimeEntrySeconds;
use App\Support\Api\PathRecords;
use App\Support\Events\ClassEndings;
use App\Support\People\PersonReferenceHolders;
use Illuminate\Support\ServiceProvider;

/**
 * When each instructor really started and stopped a class (docs/design.md INS-1, INS-2,
 * POR-12): Start class, End class, the stops that submitting a class's attendance records, an admin's correction and a
 * class's list of them.
 *
 * It registers its holder of references to people for a merge, removes a class's entries before the
 * events part gives it another start, and records the stops as the registrations part submits attendance. Its paths name an event and a person,
 * which the events and the people parts resolve.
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
        $this->app->singleton(ClassTimes::class, TimeEntrySeconds::class);
        $this->app->singleton(TimeEntries::class);
        $this->app->singleton(TimeEntryResources::class);
        $this->app->singleton(TimeEntryClassEnding::class);
        $this->app->singleton(TimeEntryRemoval::class);
        $this->app->singleton(TimeEntryReferenceHolder::class);
        $this->app->singleton(TimeEntrySeconds::class);
        $this->app->singleton(TimeEntryRecordResource::class);
    }

    /**
     * Register the part's holder of references to people, and what it records as a class ends.
     */
    public function boot(): void
    {
        $this->app->make(ClassEndings::class)->register(fn (): ClassEnding => $this->app->make(TimeEntryClassEnding::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(TimeEntryReferenceHolder::class));
        $this->app->make(PathRecords::class)->registerResource(TimeEntryRecordResource::NAME, fn (): PathRecordResource => $this->app->make(TimeEntryRecordResource::class));
    }
}
