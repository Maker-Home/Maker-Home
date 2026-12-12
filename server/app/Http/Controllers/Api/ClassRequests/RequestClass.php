<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ClassRequests;

use App\Http\Requests\ClassRequests\RequestClassRequest;
use App\Http\Resources\ClassRequests\ClassRequest;
use App\Models\People\Person;
use App\Services\ClassRequests\ClassRequestResources;
use App\Services\ClassRequests\ClassRequests;
use App\Services\Events\EventAudiences;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Ask for a class (docs/design.md EVT-17): a person signed in asks for a course to be scheduled, or
 * suggests a class that does not exist yet, with the days and times that suit them, from the page of a
 * course or the portal's page of classes. They are told first when a class of the course is published.
 * Asking is refused while a class of the course is coming, since the person registers for it or joins its
 * waitlist instead. A suggestion goes to the admins who run events.
 */
final readonly class RequestClass
{
    /**
     * @param  ClassRequests  $requests  Makes the request.
     * @param  ClassRequestResources  $resources  The answer.
     * @param  EventAudiences  $audiences  Whether the caller is a member now.
     */
    public function __construct(
        private ClassRequests $requests,
        private ClassRequestResources $resources,
        private EventAudiences $audiences,
    ) {}

    /**
     * Ask.
     *
     * @param  RequestClassRequest  $request  The course or the suggestion, and the days and times.
     * @param  Person  $personId  The person the path names, who asks for themselves.
     * @return ClassRequest|Refusal A refusal: `audienceExcludes` for a person who is not a member where only
     *                              members may ask, or the course is for members; `unknownReference` for
     *                              a course not offered; `classScheduled` while a class of the course is
     *                              coming; `alreadyRequested` for a second open request for one course;
     *                              `overLimit` past the open suggestions one person may have.
     */
    public function __invoke(RequestClassRequest $request, Person $personId): ClassRequest|Refusal
    {
        $made = $this->requests->request($personId, $request->ask(), $this->audiences->viewerOf(Caller::of($request))->excluded);

        return $made instanceof Refusal ? $made : $this->resources->of([$made])[0];
    }
}
