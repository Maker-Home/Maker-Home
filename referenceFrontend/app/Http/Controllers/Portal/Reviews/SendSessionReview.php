<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Reviews;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\RecordTags;
use App\Support\Portal\SessionReviewForm;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/registrations/{registrationId}/review/{sessionReviewId}`: Send review on the person's
 * page of their review (docs/design.md EVT-47, `submitSessionReview`), with their own token, the questions
 * answered, the fixed question where it was answered, and the review's version tag, so a second press is
 * refused as answered already. Sent, it acts in place: the card is drawn again with the answers read back
 * ({@see ShowSessionReview::CARD}). A refusal comes back to the card in the server's words, beside the
 * question it names, with what was typed.
 */
final readonly class SendSessionReview
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  FormOutcome  $outcome  How the write is answered.
     * @param  UrlGenerator  $urls  The page.
     */
    public function __construct(
        private ApiClient $api,
        private RefusalsForPeople $refusals,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form: the answers, each question's type, the fixed question and the version tag.
     * @param  string  $registrationId  The registration, from the path.
     * @param  string  $sessionReviewId  Its review, from the path.
     */
    public function __invoke(Request $request, string $registrationId, string $sessionReviewId): RedirectResponse
    {
        $page = $this->urls->route('portal.sessionReview.show', ['registrationId' => $registrationId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'submitSessionReview', SessionReviewForm::FORM, $page);
        }
        $submit = SessionReviewForm::toSubmit($request);
        $sent = $this->api->submitSessionReview($sessionReviewId, $submit['body'], $etag);
        if ($sent instanceof Refusal) {
            return $this->outcome->refusedShown($request, SessionReviewForm::atQuestions($this->refusals->forPerson($sent, 'submitSessionReview'), $submit['keys']), SessionReviewForm::FORM, $page);
        }

        return $this->outcome->shown($request, $page, ShowSessionReview::CARD);
    }
}
