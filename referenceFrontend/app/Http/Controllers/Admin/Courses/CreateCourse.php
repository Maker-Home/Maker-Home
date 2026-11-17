<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Courses;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/courses`: make a course (docs/design.md EVT-1, EVT-5, createCourse), with its name, its
 * description and the defaults it gives its classes. A default left empty is left out, so the course
 * gives none, and never sent as zero ({@see CourseInput}). A price in another currency than the
 * organization's is refused by the API, on its field. The form carries the idempotency key its page drew,
 * so a second press makes no second course (API-4, R64).
 */
final readonly class CreateCourse
{
    /** The form's name on its page. */
    public const string FORM = 'course';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The course's page and the form's.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $course = (new CourseInput($request))->toCreate();
        $made = $course instanceof Refusal ? $course : $this->api->createCourse($course, FormInput::text($request, IdempotencyKeys::FIELD));
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'createCourse', self::FORM, $this->urls->route('admin.courses.create'));
        }

        return $this->outcome->done($request, $this->urls->route('admin.courses.show', ['courseId' => $made->id]), 'The course was created.');
    }
}
