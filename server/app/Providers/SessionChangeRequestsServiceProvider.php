<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Tasks\TaskListReader;
use App\Enums\Catalogue\TaskListKey;
use App\Http\Controllers\Api\SessionChangeRequests\ReadSessionChangeRequest;
use App\Http\Resources\SessionChangeRequests\SessionChangeRequest as SessionChangeRequestResource;
use App\Models\SessionChangeRequests\SessionChangeRequest;
use App\Services\Audit\AuditRecordNames;
use App\Services\SessionChangeRequests\InstructorRequestsTaskList;
use App\Services\SessionChangeRequests\PendingChangeRequests;
use App\Services\SessionChangeRequests\SessionChangedByInstructorNotice;
use App\Services\SessionChangeRequests\SessionChangeRequestNotices;
use App\Services\SessionChangeRequests\SessionChangeRequestPathResolver;
use App\Services\SessionChangeRequests\SessionChangeRequestReader;
use App\Services\SessionChangeRequests\SessionChangeRequestReferenceHolder;
use App\Services\SessionChangeRequests\SessionChangeRequestResources;
use App\Services\SessionChangeRequests\SessionChangeRequests;
use App\Services\SessionChangeRequests\SessionChangeRequestVisibility;
use App\Services\SessionChangeRequests\SessionSignUps;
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
 * It resolves the path parameter `sessionChangeRequestId`, registers its holder of references to people for
 * a merge, declares the events role's task list of requests from instructors, and declares its two notices to
 * the instructor and its two to the events role of a class its instructor moved or canceled themselves.
 */
final class SessionChangeRequestsServiceProvider extends ServiceProvider
{
    /**
     * Bind each of the part's stateless services once.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(SessionChangedByInstructorNotice::class);
        $this->app->singleton(SessionSignUps::class);
        $this->app->singleton(SessionChangeRequestResources::class);
        $this->app->singleton(SessionChangeRequestNotices::class);
        $this->app->singleton(SessionChangeRequestPathResolver::class);
        $this->app->singleton(SessionChangeRequestReader::class);
        $this->app->singleton(SessionChangeRequestReferenceHolder::class);
        $this->app->singleton(SessionChangeRequestVisibility::class);
        $this->app->singleton(SessionChangeRequests::class);
        $this->app->singleton(InstructorRequestsTaskList::class);
        $this->app->singleton(PendingChangeRequests::class);
    }

    /**
     * Declare the part's path parameter, holder, task list and notices.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        $recordNames->addThroughParent(SessionChangeRequest::class);
        $this->app->make(PathRecords::class)->register('sessionChangeRequestId', fn (): PathRecordResolver => $this->app->make(SessionChangeRequestPathResolver::class));
        $this->app->make(PathRecords::class)->registerResource('sessionChangeRequestId', fn (): PathRecordResource => new LockedRowResource($this->app->make(ReadPermission::class), 'sessionChangeRequestId', SessionChangeRequest::class, ReadSessionChangeRequest::class, fn (SessionChangeRequest $request, Caller $caller): ?SessionChangeRequestResource => $this->app->make(SessionChangeRequestResources::class)->read($request, $caller)));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(SessionChangeRequestReferenceHolder::class));
        $this->app->make(TaskListDeclarations::class)->declare(new TaskListDeclaration(TaskListKey::InstructorRequests, 'Requests from instructors', [TaskListKey::InstructorRequests->startingRole()], fn (): TaskListReader => $this->app->make(InstructorRequestsTaskList::class)));
        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach ([...SessionChangeRequestNotices::entries(), ...SessionChangedByInstructorNotice::entries()] as $entry) {
            $catalogue->declare($entry);
        }
    }
}
