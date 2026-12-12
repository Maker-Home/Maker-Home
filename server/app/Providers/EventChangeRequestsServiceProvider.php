<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Tasks\TaskListReader;
use App\Enums\Catalogue\TaskListKey;
use App\Http\Controllers\Api\EventChangeRequests\ReadEventChangeRequest;
use App\Http\Resources\EventChangeRequests\EventChangeRequest as EventChangeRequestResource;
use App\Models\EventChangeRequests\EventChangeRequest;
use App\Services\EventChangeRequests\ClassChangedByInstructorNotice;
use App\Services\EventChangeRequests\ClassSignUps;
use App\Services\EventChangeRequests\EventChangeRequestNotices;
use App\Services\EventChangeRequests\EventChangeRequestPathResolver;
use App\Services\EventChangeRequests\EventChangeRequestReader;
use App\Services\EventChangeRequests\EventChangeRequestReferenceHolder;
use App\Services\EventChangeRequests\EventChangeRequestResources;
use App\Services\EventChangeRequests\EventChangeRequests;
use App\Services\EventChangeRequests\EventChangeRequestVisibility;
use App\Services\EventChangeRequests\InstructorRequestsTaskList;
use App\Services\EventChangeRequests\PendingChangeRequests;
use App\Support\Api\Caller;
use App\Support\Api\LockedRowResource;
use App\Support\Api\PathRecords;
use App\Support\Api\ReadPermission;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\People\PersonReferenceHolders;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Support\ServiceProvider;

/**
 * Requests to move or cancel a class (docs/design.md EVT-11): an instructor's ask of a class they teach,
 * and an admin's approval or decline of it.
 *
 * It resolves the path parameter `eventChangeRequestId`, registers its holder of references to people for
 * a merge, declares the events role's task list of requests from instructors, and declares its two notices to
 * the instructor and its two to the events role of a class its instructor moved or canceled themselves.
 */
final class EventChangeRequestsServiceProvider extends ServiceProvider
{
    /**
     * Bind each of the part's stateless services once.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(ClassChangedByInstructorNotice::class);
        $this->app->singleton(ClassSignUps::class);
        $this->app->singleton(EventChangeRequestResources::class);
        $this->app->singleton(EventChangeRequestNotices::class);
        $this->app->singleton(EventChangeRequestPathResolver::class);
        $this->app->singleton(EventChangeRequestReader::class);
        $this->app->singleton(EventChangeRequestReferenceHolder::class);
        $this->app->singleton(EventChangeRequestVisibility::class);
        $this->app->singleton(EventChangeRequests::class);
        $this->app->singleton(InstructorRequestsTaskList::class);
        $this->app->singleton(PendingChangeRequests::class);
    }

    /**
     * Declare the part's path parameter, holder, task list and notices.
     */
    public function boot(): void
    {
        $this->app->make(PathRecords::class)->register('eventChangeRequestId', fn (): PathRecordResolver => $this->app->make(EventChangeRequestPathResolver::class));
        $this->app->make(PathRecords::class)->registerResource('eventChangeRequestId', fn (): PathRecordResource => new LockedRowResource($this->app->make(ReadPermission::class), 'eventChangeRequestId', EventChangeRequest::class, ReadEventChangeRequest::class, fn (EventChangeRequest $request, Caller $caller): ?EventChangeRequestResource => $this->app->make(EventChangeRequestResources::class)->read($request, $caller)));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(EventChangeRequestReferenceHolder::class));
        $this->app->make(TaskListDeclarations::class)->declare(new TaskListDeclaration(TaskListKey::InstructorRequests, 'Requests from instructors', [TaskListKey::InstructorRequests->startingRole()], fn (): TaskListReader => $this->app->make(InstructorRequestsTaskList::class)));
        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach ([...EventChangeRequestNotices::entries(), ...ClassChangedByInstructorNotice::entries()] as $entry) {
            $catalogue->declare($entry);
        }
    }
}
