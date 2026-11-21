<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordAnswer;
use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Queues\QueueReader;
use App\Enums\Catalogue\QueueKey;
use App\Http\Controllers\Api\EventChangeRequests\ReadEventChangeRequest;
use App\Http\Resources\EventChangeRequests\EventChangeRequest as EventChangeRequestAnswer;
use App\Models\EventChangeRequests\EventChangeRequest;
use App\Services\EventChangeRequests\ClassChangedByInstructorNotice;
use App\Services\EventChangeRequests\EventChangeRequestAnswers;
use App\Services\EventChangeRequests\EventChangeRequestNotices;
use App\Services\EventChangeRequests\EventChangeRequestPathResolver;
use App\Services\EventChangeRequests\EventChangeRequestReferenceHolder;
use App\Services\EventChangeRequests\InstructorRequestsQueue;
use App\Support\Api\Caller;
use App\Support\Api\LockedRowAnswer;
use App\Support\Api\PathRecords;
use App\Support\Api\ReadPermission;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\People\PersonReferenceHolders;
use App\Support\Queues\QueueDeclaration;
use App\Support\Queues\QueueDeclarations;
use Illuminate\Support\ServiceProvider;

/**
 * Requests to move or cancel a class (docs/design.md EVT-11): an instructor's ask of a class they teach,
 * and an admin's approval or decline of it.
 *
 * It resolves the path parameter `eventChangeRequestId`, registers its holder of references to people for
 * a merge, declares the events role's queue of requests from instructors, and declares its two notices to
 * the instructor and its two to the events role of a class its instructor moved or canceled themselves.
 */
final class EventChangeRequestsServiceProvider extends ServiceProvider
{
    /**
     * Declare the part's path parameter, holder, queue and notices.
     */
    public function boot(): void
    {
        $this->app->make(PathRecords::class)->register('eventChangeRequestId', fn (): PathRecordResolver => $this->app->make(EventChangeRequestPathResolver::class));
        $this->app->make(PathRecords::class)->registerAnswer('eventChangeRequestId', fn (): PathRecordAnswer => new LockedRowAnswer($this->app->make(ReadPermission::class), 'eventChangeRequestId', EventChangeRequest::class, ReadEventChangeRequest::class, fn (EventChangeRequest $request, Caller $caller): ?EventChangeRequestAnswer => $this->app->make(EventChangeRequestAnswers::class)->read($request, $caller)));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(EventChangeRequestReferenceHolder::class));
        $this->app->make(QueueDeclarations::class)->declare(new QueueDeclaration(QueueKey::InstructorRequests, 'Requests from instructors', [QueueKey::InstructorRequests->startingRole()], fn (): QueueReader => $this->app->make(InstructorRequestsQueue::class)));
        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach ([...EventChangeRequestNotices::entries(), ...ClassChangedByInstructorNotice::entries()] as $entry) {
            $catalogue->declare($entry);
        }
    }
}
