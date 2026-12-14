<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Picks;

use App\ApiClient\ApiPool;
use App\ApiClient\CourseInstructor;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Support\Admin\FormInput;
use App\Support\Admin\RespondsWith;
use App\Support\Kit\Pills;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET|POST /admin/picks/courseInstructors?within=<courseId>`: the instructors of one course whose name holds
 * the words searched for, for the line of pills that names who teaches a new class of it (docs/design.md
 * EVT-11: a class's instructors are among its course's), each by name, as listCourseInstructors answers
 * them. A course with none says so where nothing was typed.
 */
#[RespondsWith(PageReason::ScriptCall)]
final readonly class SearchCourseInstructors
{
    /** What the page says where the course has no instructor and nothing was typed. */
    public const string NONE = 'This course has no instructors yet.';

    /** The most of a course's instructors read to search among. */
    private const int PAGE = 200;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PickSearch  $search  The page.
     */
    public function __construct(
        private ApiPool $pool,
        private PickSearch $search,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the words and the course's id ({@see Pills::WITHIN}) in its query.
     */
    public function __invoke(Request $request): Response
    {
        $courseId = FormInput::query($request, Pills::WITHIN) ?? '';

        return $this->search->page($request, 'Add an instructor', ['listCourseInstructors'], function (string $words) use ($courseId): array|Refusal {
            if ($courseId === '') {
                return [];
            }
            $listed = $this->pool->listCourseInstructors($courseId, limit: self::PAGE)->answer();
            if ($listed instanceof Refusal) {
                return $listed;
            }

            return PickSearch::matching(array_map(static fn (CourseInstructor $row): array => ['id' => $row->person->id, 'name' => $row->person->name, 'type' => null], $listed->items), $words);
        }, 'listCourseInstructors', $courseId === '' ? null : $courseId, self::NONE);
    }
}
