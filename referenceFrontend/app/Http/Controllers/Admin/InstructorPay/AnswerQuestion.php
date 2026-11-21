<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\AnswerInstructorEarningQuestionRequest;
use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/instructorPay/classes/{eventId}/earnings/{instructorEarningId}/answer`: Answer's Send
 * (docs/design.md INS-7, answerInstructorEarningQuestion): the treasurer's answer to the instructor's
 * question on the line, and back to the Questions tab at the page it was opened from (`cursor`, which the
 * form carries), which the line has left. The operation takes no idempotency key: a question is answered
 * once, so a second Send, or the same one sent again after an answer that did not arrive, finds no
 * question waiting and is refused as not found, and nothing is written twice. An empty answer is marked
 * and nothing is sent. A refusal goes back to the form in the API's words, beside Answer where it names
 * the note.
 */
final readonly class AnswerQuestion
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The form and the tab.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  MoneyForms  $forms  A field that cannot be sent.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private MoneyForms $forms,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `note` and the tab's page.
     * @param  string  $eventId  The class, from the path.
     * @param  string  $instructorEarningId  The line, from the path.
     */
    public function __invoke(Request $request, string $eventId, string $instructorEarningId): RedirectResponse
    {
        $cursor = InstructorPayTabs::cursorOf($request);
        $backTo = $this->urls->route('admin.instructorPay.answerForm', array_filter(['eventId' => $eventId, 'instructorEarningId' => $instructorEarningId, 'cursor' => $cursor]));
        $note = trim(FormInput::text($request, 'note'));
        if ($note === '') {
            return $this->forms->notSent($request, ShowAnswerQuestion::FORM, $backTo, ['note' => 'Write the answer.']);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'answerInstructorEarningQuestion', ShowAnswerQuestion::FORM, $backTo);
        }
        $answered = $this->api->answerInstructorEarningQuestion($instructorEarningId, new AnswerInstructorEarningQuestionRequest($note), $etag);
        if ($answered instanceof Refusal) {
            return $this->outcome->refused($request, $answered, 'answerInstructorEarningQuestion', ShowAnswerQuestion::FORM, $backTo);
        }

        return $this->outcome->done($request, InstructorPayTabs::atPage($this->urls->route('admin.instructorPay.questions'), $cursor),
            'Your answer to '.$answered->instructor->name.' is sent.');
    }
}
