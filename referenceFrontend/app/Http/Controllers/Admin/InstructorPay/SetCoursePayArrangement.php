<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\ApiClient;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\SetCoursePayArrangementRequest;
use App\ApiClient\SetCoursePayArrangementRequestAmount;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/courses/{courseId}/payArrangement`: set how the instructors of every class of a course are
 * paid (docs/design.md INS-3, setCoursePayArrangement), sending the chosen type's fields alone
 * ({@see PayArrangementInput}). On to the course's page; a field that cannot be read, or the API's refusal,
 * goes back to the form with what was entered kept.
 */
final readonly class SetCoursePayArrangement
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The form and the course's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  MoneyForms  $fields  A field that cannot be sent.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private MoneyForms $fields,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form.
     * @param  string  $courseId  The course's id, from the path.
     */
    public function __invoke(Request $request, string $courseId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.courses.payArrangement.edit', ['courseId' => $courseId]);
        $input = PayArrangementInput::from($request);
        if ($input->type === null || $input->faults !== []) {
            return $this->fields->notSent($request, PayArrangementInput::FORM, $backTo, $input->faults);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'setCoursePayArrangement', PayArrangementInput::FORM, $backTo);
        }
        $set = $this->api->setCoursePayArrangement($courseId, new SetCoursePayArrangementRequest(
            $input->type,
            $input->amount === null ? Omitted::Field : new SetCoursePayArrangementRequestAmount($input->amount, $input->currency),
            $input->per ?? Omitted::Field,
            $input->hours ?? Omitted::Field,
            $input->percent ?? Omitted::Field,
            $input->materialsFeeCounts ?? Omitted::Field,
        ), $etag);
        if ($set instanceof Refusal) {
            return $this->outcome->refused($request, $set, 'setCoursePayArrangement', PayArrangementInput::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('admin.courses.show', ['courseId' => $courseId]), 'Instructor pay saved.');
    }
}
