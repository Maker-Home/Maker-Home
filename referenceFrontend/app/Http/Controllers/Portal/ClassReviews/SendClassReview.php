<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\ClassReviews;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\RecordTags;
use App\Support\Portal\ClassReviewForm;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/registrations/{eventRegistrationId}/review/{classReviewId}`: Send review on the person's
 * page of their review (docs/design.md EVT-47, `submitClassReview`), with their own token, the questions
 * answered, the fixed question where it was answered, and the review's version tag, so a second press is
 * refused as answered already. Sent, it acts in place: the card is drawn again with the answers read back
 * ({@see ShowClassReview::CARD}). A refusal comes back to the card in the server's words, beside the
 * question it names, with what was typed.
 */
final readonly class SendClassReview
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
     * @param  string  $eventRegistrationId  The registration, from the path.
     * @param  string  $classReviewId  Its review, from the path.
     */
    public function __invoke(Request $request, string $eventRegistrationId, string $classReviewId): RedirectResponse
    {
        $page = $this->urls->route('portal.classReview.show', ['eventRegistrationId' => $eventRegistrationId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'submitClassReview', ClassReviewForm::FORM, $page);
        }
        $submit = ClassReviewForm::toSubmit($request);
        $sent = $this->api->submitClassReview($classReviewId, $submit['body'], $etag);
        if ($sent instanceof Refusal) {
            return $this->outcome->refusedShown($request, ClassReviewForm::atQuestions($this->refusals->forPerson($sent, 'submitClassReview'), $submit['keys']), ClassReviewForm::FORM, $page);
        }

        return $this->outcome->shown($request, $page, ShowClassReview::CARD);
    }
}
