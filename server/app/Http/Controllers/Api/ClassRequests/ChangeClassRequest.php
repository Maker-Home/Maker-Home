<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ClassRequests;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\ClassRequests\ChangeClassRequestRequest;
use App\Http\Resources\ClassRequests\ClassRequest;
use App\Models\ClassRequests\ClassRequest as ClassRequestRecord;
use App\Services\ClassRequests\ClassRequestAnswers;
use App\Services\ClassRequests\ClassRequests;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Change a class request (docs/design.md EVT-17): its person, or an admin who runs events, changes the
 * days and times that suit, from the portal's list of requests or the admins' list. An admin who runs
 * events also puts a suggestion under a course, after which it counts as an ask for that course.
 */
final readonly class ChangeClassRequest
{
    /**
     * @param  ClassRequests  $requests  Changes it.
     * @param  ClassRequestAnswers  $answers  The answer.
     * @param  PermissionAnswer  $permissions  Whether the caller manages every request.
     */
    public function __construct(
        private ClassRequests $requests,
        private ClassRequestAnswers $answers,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeClassRequestRequest  $request  What changes.
     * @param  ClassRequestRecord  $classRequestId  The request the path names.
     * @return ClassRequest|Refusal A refusal: `malformed` for a course sent for a request that is no
     *                              suggestion; `permissionMissing` for a course sent by its person;
     *                              `unknownReference` for a course not offered; `classScheduled` while a
     *                              class of the course is coming; `alreadyRequested` where the person has an
     *                              open request for the course.
     */
    public function __invoke(ChangeClassRequestRequest $request, ClassRequestRecord $classRequestId): ClassRequest|Refusal
    {
        $byRole = $this->permissions->holdsForEveryRecord(Caller::of($request), Permission::EventsClassRequestManage) === true;
        $changed = $this->requests->change($classRequestId, $request->change(), $byRole);

        return $changed instanceof Refusal ? $changed : $this->answers->of([$changed])[0];
    }
}
