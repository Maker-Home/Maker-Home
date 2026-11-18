<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Classes;

use App\ApiClient\ApiClient;
use App\ApiClient\ClassRequest;
use App\ApiClient\ClassRequestStatus;
use App\ApiClient\Course;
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
     * @param  ApiClient  $api  The API.
     */
    public function __construct(private ApiClient $api) {}

    /**
     * Every course the person can come to.
     *
     * @return list<Course>|Refusal
     */
    public function courses(): array|Refusal
    {
        $courses = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $this->api->listCourses(cursor: $cursor);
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
     * @return list<ClassRequest>|Refusal
     */
    public function openRequests(string $personId): array|Refusal
    {
        $requests = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $this->api->listPersonClassRequests($personId, null, ClassRequestStatus::Open, null, $cursor);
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
