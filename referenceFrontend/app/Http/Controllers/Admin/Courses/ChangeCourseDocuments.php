<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Courses;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeCourseRequest;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Documents\CarriedDocuments;
use App\Services\Admin\FormOutcome;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/courses/{courseId}/documents`: Choose documents' save, the documents a course carries set
 * whole, in the order of the positions sent (docs/design.md CNT-7, changeCourse), with `documentIds` alone, and
 * back to the course's page, whose card Documents is redrawn. It is the course's own form, apart from Edit:
 * changeCourse takes no version tag yet. A refusal goes back to the form in the API's words, with the ticks
 * sent put back.
 */
final readonly class ChangeCourseDocuments
{
    /** The part of the course's page that holds its documents, which the save redraws. */
    public const string PART = 'courseDocuments';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The course's page and the form.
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
     * @param  Request  $request  The form, with the documents ticked.
     * @param  string  $courseId  The course's id, from the path.
     */
    public function __invoke(Request $request, string $courseId): RedirectResponse
    {
        $changed = $this->api->changeCourse($courseId, new ChangeCourseRequest(documentIds: CarriedDocuments::sent($request)));
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeCourse', CarriedDocuments::FORM, $this->urls->route('admin.courses.documents', ['courseId' => $courseId]));
        }

        return $this->outcome->done($request, $this->urls->route('admin.courses.show', ['courseId' => $courseId]), 'The documents were saved.');
    }
}
