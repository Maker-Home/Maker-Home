<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Courses;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Documents\CarriedDocuments;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/courses/{courseId}/documents`: Choose documents, the form that sets the documents a course
 * carries (docs/design.md CNT-7, EVT-1, readCourse, listDocuments): a tick for every document not deleted,
 * those the course carries first in its order and the rest by title ({@see CarriedDocuments}). A person
 * finds them on each class of it and on their registration, and each that must be signed is asked of them,
 * in this order. A form's own page, which the course's page opens in a modal. It opens only for a person
 * whose role reads every course ({@see AdminAnswers::unlessRoleGives()}), as the course's other forms do. The
 * form carries the course's version tag as this page read it ({@see RecordTags}).
 */
final readonly class ShowCourseDocuments
{
    /** The page's title where it is refused. */
    public const string TITLE = 'Choose documents';

    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $pages  The refused page.
     * @param  CarriedDocuments  $documents  The documents to choose from.
     * @param  Factory  $views  Blade.
     * @param  UrlGenerator  $urls  The course's page and where the form is sent.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $pages,
        private CarriedDocuments $documents,
        private Factory $views,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the form's last sending left.
     * @param  string  $courseId  The course's id, from the path.
     */
    public function __invoke(Request $request, string $courseId): Response
    {
        $unopened = $this->pages->unlessRoleGives(PermissionKey::EventsCourseView, self::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $course = $this->api->readCourse($courseId);
        if ($course instanceof Refusal) {
            return $this->pages->refusedPage($course, 'readCourse', self::TITLE);
        }

        return new Response($this->views->make('admin.documents.choose', [
            'name' => $course->name,
            'back' => $this->urls->route('admin.courses.show', ['courseId' => $courseId]),
            'action' => $this->urls->route('admin.courses.documents.change', ['courseId' => $courseId]),
            'signedInOrder' => true,
            'rows' => $this->documents->rows($course->documents, $request),
            'etag' => RecordTags::forForm($request, CarriedDocuments::FORM, $course->etag),
        ])->render());
    }
}
