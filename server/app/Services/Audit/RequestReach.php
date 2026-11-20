<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Enums\ActorOrigin;
use App\Enums\LogContextKey;
use App\Support\Audit\Actor;
use Illuminate\Log\Context\Repository;

/**
 * How a request reached the records its audit entries are about, where it reached them through a course
 * (docs/design.md AUD-1, AUD-2, PRM-5, EVT-1): each course through which the caller acted on or read a
 * person as their instructor, noted by the permission function as it answers (a yes through a holding
 * limited to a course, or a person read as the caller's student), and named on every change entry and every
 * recorded reading the request then writes, as the one fact `throughCourses`. So an act an instructor does
 * through a course, recording an ID check, assigning a card, setting a course's field or reading a student's
 * photo, says in the trail which course it was reached through.
 *
 * It is the request's own: notes are kept under the request id, and a note for another request starts
 * afresh, so nothing of one request is named on another's entries. Only an entry written for an API
 * request names them; a job, an import or a command names none, though a job carries its origin's id.
 */
final class RequestReach
{
    /** The request the notes are of; null for none yet. */
    private ?string $requestId = null;

    /** @var list<string> The public ids of the courses noted, each once, in the order noted. */
    private array $courses = [];

    /**
     * @param  Repository  $context  Laravel's Context, which holds the request id.
     */
    public function __construct(private readonly Repository $context) {}

    /**
     * Note that this request reached a record through a course: a yes given through the course's limit, or a person read as the caller's student through it. Nothing is noted outside a request.
     *
     * @param  string  $coursePublicId  The course's public id.
     */
    public function throughCourse(string $coursePublicId): void
    {
        $requestId = $this->context->get(LogContextKey::RequestId->value);
        if (! is_string($requestId) || $requestId === '') {
            return;
        }
        if ($requestId !== $this->requestId) {
            $this->requestId = $requestId;
            $this->courses = [];
        }
        if (! in_array($coursePublicId, $this->courses, true)) {
            $this->courses[] = $coursePublicId;
        }
    }

    /**
     * The facts an entry written by an actor names of how its request was reached: `throughCourses`, the
     * courses noted, joined by commas, where the actor acts for the request that noted them; none otherwise.
     *
     * @param  Actor  $actor  Who writes the entry.
     * @return array<string, string>
     */
    public function factsFor(Actor $actor): array
    {
        if ($actor->origin !== ActorOrigin::Request || $actor->requestId === null || $actor->requestId !== $this->requestId || $this->courses === []) {
            return [];
        }

        return ['throughCourses' => implode(',', $this->courses)];
    }
}
