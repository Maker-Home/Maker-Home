<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching\Pay;

use App\ApiClient\ApiClient;
use App\ApiClient\QuestionInstructorEarningRequest;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /portal/teaching/pay/earnings/{instructorEarningId}/question`: Send, from Ask about this
 * ({@see ShowAskAboutEarning}), which calls `questionInstructorEarning` with the question typed (docs/design.md
 * INS-7). The operation takes no idempotency key: a line holds one question without an answer at most, so
 * a second Send, or the same one sent again after an answer that did not arrive, is refused as asked
 * already and asks nothing more. An empty question is marked and nothing is sent. A refusal goes back to
 * the form in the server's words, beside Your question where it names the note, what was typed kept;
 * done, Your pay at the page and the year the form was opened from says the question is sent, and the
 * line says when it was asked.
 */
final readonly class AskAboutEarning
{
    /** What Your pay says once the question is sent. */
    public const string SENT = 'Your question is sent to the treasurer.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The form's page and Your pay.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `note`, and the page of lines and the year it was opened from.
     * @param  string  $instructorEarningId  The line, from the path.
     */
    public function __invoke(Request $request, string $instructorEarningId): RedirectResponse
    {
        $kept = ShowAskAboutEarning::keptOf($request);
        $backTo = $this->urls->route('portal.teaching.pay.ask', ['instructorEarningId' => $instructorEarningId, ...$kept]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'questionInstructorEarning', ShowAskAboutEarning::FORM, $backTo);
        }
        $note = trim(FormInput::text($request, 'note'));
        $asked = $note === ''
            ? new Refusal(new RefusalError(RefusalCode::Malformed->value, 'Some of what was sent is not right.', 'The frontend did not send the form: the question is empty.', ['note' => 'Write your question.'], null, null, null, null, null, null, null, null, null, null, null, null))
            : $this->api->questionInstructorEarning($instructorEarningId, new QuestionInstructorEarningRequest($note), $etag);
        if ($asked instanceof Refusal) {
            return $this->outcome->refused($request, $asked, 'questionInstructorEarning', ShowAskAboutEarning::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('portal.teaching.pay', $kept), self::SENT);
    }
}
