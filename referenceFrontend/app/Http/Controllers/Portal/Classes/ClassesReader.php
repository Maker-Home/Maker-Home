<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Classes;

use App\ApiClient\ApiPool;
use App\ApiClient\ClassRequest;
use App\ApiClient\ClassRequestList;
use App\ApiClient\ClassRequestStatus;
use App\ApiClient\Course;
use App\ApiClient\CourseList;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;

/**
 * What the member's page of classes lists (docs/design.md EVT-17), every page of each that the server
 * has: the courses the person can come to (`listCourses`), in the server's order, and the person's open
 * requests (`listPersonClassRequests`), newest first. A refusal of any page is the answer.
 */
final readonly class ClassesReader
{
    /** The most pages of a list it reads. */
    public const int MOST_PAGES = 20;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     */
    public function __construct(private ApiPool $pool) {}

    /**
     * The first page of the courses, added to the request's pool, as {@see courses()} reads it.
     *
     * @return PendingCall<CourseList>
     */
    public function askCourses(): PendingCall
    {
        return $this->pool->listCourses();
    }

    /**
     * The first page of a person's open requests, added to the request's pool, as {@see openRequests()} reads it.
     *
     * @param  string  $personId  The person.
     * @return PendingCall<ClassRequestList>
     */
    public function askOpenRequests(string $personId): PendingCall
    {
        return $this->pool->listPersonClassRequests($personId, null, ClassRequestStatus::Open);
    }

    /**
     * Every course the person can come to.
     *
     * @param  ?PendingCall<CourseList>  $first  The first page, asked ({@see askCourses()}); null to read it here.
     * @return list<Course>|Refusal
     */
    public function courses(?PendingCall $first = null): array|Refusal
    {
        $courses = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $pages === 0 && $first !== null ? $first->answer() : $this->pool->listCourses(cursor: $cursor)->answer();
            if ($page instanceof Refusal) {
                return $page;
            }
            $courses = [...$courses, ...$page->items];
            $cursor = $page->nextCursor;
            $pages++;
        } while ($cursor !== null && $pages < self::MOST_PAGES);

        return $courses;
    }

    /**
     * Every open request of the person, for a course or a suggestion.
     *
     * @param  string  $personId  The person signed in.
     * @param  ?PendingCall<ClassRequestList>  $first  The first page, asked ({@see askOpenRequests()}); null to read it here.
     * @return list<ClassRequest>|Refusal
     */
    public function openRequests(string $personId, ?PendingCall $first = null): array|Refusal
    {
        $requests = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $pages === 0 && $first !== null ? $first->answer() : $this->pool->listPersonClassRequests($personId, null, ClassRequestStatus::Open, null, $cursor)->answer();
            if ($page instanceof Refusal) {
                return $page;
            }
            $requests = [...$requests, ...$page->items];
            $cursor = $page->nextCursor;
            $pages++;
        } while ($cursor !== null && $pages < self::MOST_PAGES);

        return $requests;
    }
}
