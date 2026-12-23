<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Tasks\TaskListReader;
use App\Enums\Catalogue\TaskListKey;
use App\Http\Controllers\Api\InstructorApplications\ListPersonInstructorApplications;
use App\Http\Resources\InstructorApplications\InstructorApplication as InstructorApplicationResource;
use App\Models\InstructorApplications\InstructorApplication;
use App\Services\Audit\AuditRecordNames;
use App\Services\InstructorApplications\InstructorApplicationLists;
use App\Services\InstructorApplications\InstructorApplicationNotices;
use App\Services\InstructorApplications\InstructorApplicationPathResolver;
use App\Services\InstructorApplications\InstructorApplicationReader;
use App\Services\InstructorApplications\InstructorApplicationReferenceHolder;
use App\Services\InstructorApplications\InstructorApplicationResources;
use App\Services\InstructorApplications\InstructorApplications;
use App\Services\InstructorApplications\InstructorApplicationsTaskList;
use App\Services\InstructorApplications\InstructorApplicationTables;
use App\Services\InstructorApplications\PersonOfInstructorApplication;
use App\Services\InstructorApplications\ProgramApplications;
use App\Support\Api\LockedRowResource;
use App\Support\Api\PathRecords;
use App\Support\Api\ReadPermission;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\RecordNames;
use App\Support\People\PersonReferenceHolders;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Support\ServiceProvider;

/**
 * Instructor applications (EVT-41): a member applies to teach a program that needs more
 * instructors, and an admin who manages sessions evaluates them and certifies them to teach it, or declines.
 *
 * A notice to a role names an application by its program. The task list is the events role's.
 */
final class InstructorApplicationsServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's services once.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(InstructorApplicationTables::class);
        $this->app->singleton(ProgramApplications::class);
        $this->app->singleton(InstructorApplicationResources::class);
        $this->app->singleton(InstructorApplicationLists::class);
        $this->app->singleton(InstructorApplicationPathResolver::class);
        $this->app->singleton(InstructorApplicationReader::class);
        $this->app->singleton(InstructorApplicationReferenceHolder::class);
        $this->app->singleton(InstructorApplications::class);
        $this->app->singleton(InstructorApplicationsTaskList::class);
        $this->app->singleton(PersonOfInstructorApplication::class);
    }

    /**
     * Join the registries the part takes part in.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        $recordNames->addNamedBy(InstructorApplication::class, $recordNames->joining(InstructorApplication::class, 'person_id', ' for ', 'program_id'));
        $this->app->make(PathRecords::class)->register('instructorApplicationId', fn (): PathRecordResolver => $this->app->make(InstructorApplicationPathResolver::class));
        $this->app->make(PathRecords::class)->registerResource('instructorApplicationId', fn (): PathRecordResource => new LockedRowResource($this->app->make(ReadPermission::class), 'instructorApplicationId', InstructorApplication::class, ListPersonInstructorApplications::class, fn (InstructorApplication $application): InstructorApplicationResource => $this->app->make(InstructorApplicationResources::class)->of([$application])[0]));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(InstructorApplicationReferenceHolder::class));
        $this->app->make(RecordNames::class)->add('instructorApplicationId', fn (string $id): ?string => $this->app->make(InstructorApplicationReader::class)->programNameOf($id));
        $this->app->make(TaskListDeclarations::class)->declare(new TaskListDeclaration(TaskListKey::InstructorApplications, 'Instructor applications', [TaskListKey::InstructorApplications->startingRole()], fn (): TaskListReader => $this->app->make(InstructorApplicationsTaskList::class)));
        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (InstructorApplicationNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }
    }
}
