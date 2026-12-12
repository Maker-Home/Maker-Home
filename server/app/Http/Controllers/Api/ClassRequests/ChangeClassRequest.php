<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ClassRequests;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\ClassRequests\ChangeClassRequestRequest;
use App\Http\Resources\ClassRequests\ClassRequest;
use App\Models\ClassRequests\ClassRequest as ClassRequestRecord;
use App\Services\ClassRequests\ClassRequestAuthorization;
use App\Services\ClassRequests\ClassRequestResources;
use App\Services\ClassRequests\ClassRequests;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Change a class request (docs/design.md EVT-17): its person, or an admin who runs events, changes the
 * days and times that suit, from the portal's list of requests or the admins' list. An admin who runs
 * events also puts a suggestion under a course, after which it counts as an ask for that course, and changes
 * or clears the area it names; a steward of the suggestion's area does the same, naming only an area of
 * their own (PRM-5).
 */
final readonly class ChangeClassRequest
{
    /**
     * @param  ClassRequests  $requests  Changes it.
     * @param  ClassRequestResources  $resources  The answer.
     * @param  ClassRequestAuthorization  $authorization  Whether the caller manages the request, and the areas they may name.
     */
    public function __construct(
        private ClassRequests $requests,
        private ClassRequestResources $resources,
        private ClassRequestAuthorization $authorization,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeClassRequestRequest  $request  What changes.
     * @param  ClassRequestRecord  $classRequestId  The request the path names.
     * @return ClassRequest|Refusal A refusal: `invalidArgument` for a course or an area sent for a request that is no
     *                              suggestion; `permissionMissing` for a course or an area sent by its person;
     *                              `unknownReference` for a course not offered or an area the caller may not
     *                              name; `classScheduled` while a class of the course is coming;
     *                              `alreadyRequested` where the person has an open request for the course.
     */
    public function __invoke(ChangeClassRequestRequest $request, ClassRequestRecord $classRequestId): ClassRequest|Refusal
    {
        $caller = Caller::of($request);
        $byRole = $this->authorization->isAuthorized($caller, Permission::EventsClassRequestEdit, $classRequestId);
        $changed = $this->requests->change($classRequestId, $request->change(), $byRole, $this->authorization->areaKeys($caller, Permission::EventsClassRequestEdit));

        return $changed instanceof Refusal ? $changed : $this->resources->of([$changed])[0];
    }
}
