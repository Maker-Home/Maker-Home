<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Reviews;

use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\SinglePurposeLinkType;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Services\Links\LinkApi;
use App\Services\Links\LinkTokens;
use App\Support\Admin\RecordTags;
use App\Support\Portal\SessionReviewForm;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * `POST /sessionReviews/{sessionReviewId}`: Send review on the page a session review's link opens
 * (docs/design.md EVT-47, SEC-32, `submitSessionReview`), with the link's token, the questions answered, the
 * fixed question where it was answered, and the review's version tag, so a second press is refused as
 * answered already. The answer spends the link, so once it is sent the token is forgotten and this
 * browser's session keeps that it was sent, for the page. A refusal goes back to the page in the server's
 * words, beside the question it names, with what was typed; one that says the review was answered already
 * or closed forgets the token, and the page says so alone. A refusal after which the link does not work
 * leads to the page that says it can't be used any more. Where this browser holds no token for the review,
 * the page says the same.
 */
final readonly class SendSessionReviewLink
{
    /** The refusals that end the link: spent, expired, revoked or never one, and the 401 of a token it no longer gives. */
    private const array SPENT = [RefusalCode::NoCredential, RefusalCode::LinkRefused, RefusalCode::LinkNotWorking, RefusalCode::NotFound, RefusalCode::PermissionMissing];

    /**
     * @param  LinkApi  $links  The API with the link's token.
     * @param  LinkTokens  $tokens  The link's token.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  FormOutcome  $outcome  How the write is answered: the one path.
     * @param  Session  $session  Where it is kept that the review was sent.
     * @param  ClockInterface  $clock  Now.
     * @param  UrlGenerator  $urls  The pages.
     */
    public function __construct(
        private LinkApi $links,
        private LinkTokens $tokens,
        private RefusalsForPeople $refusals,
        private FormOutcome $outcome,
        private Session $session,
        private ClockInterface $clock,
        private UrlGenerator $urls,
    ) {}

    /**
     * Whether a refusal ends the link; any other, such as a server that is down or too many requests, is
     * drawn on the page in its words with the token kept.
     *
     * @param  Refusal  $refusal  The API's refusal.
     */
    public static function spent(Refusal $refusal): bool
    {
        return in_array(RefusalCode::tryFrom($refusal->error->code), self::SPENT, true);
    }

    /**
     * Send it.
     *
     * @param  Request  $request  The form: the answers, each question's type, the fixed question and the version tag.
     * @param  string  $sessionReviewId  The review the link is for.
     */
    public function __invoke(Request $request, string $sessionReviewId): RedirectResponse
    {
        $page = $this->urls->route('sessionReviewLinks.show', ['sessionReviewId' => $sessionReviewId], false);
        $type = SinglePurposeLinkType::SessionReview->value;
        $token = $this->tokens->tokenFor($sessionReviewId, $type, $this->clock->now()->getTimestamp());
        if ($token === null) {
            return $this->outcome->showKept($page);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'submitSessionReview', SessionReviewForm::FORM, $page);
        }
        $submit = SessionReviewForm::toSubmit($request);
        $sent = $this->links->client($token)->submitSessionReview($sessionReviewId, $submit['body'], $etag);
        if ($sent instanceof Refusal) {
            if (self::spent($sent)) {
                $this->tokens->forget($sessionReviewId, $type);

                return $this->outcome->showKept($this->urls->route('sessionReviewLinks.notWorking', [], false));
            }
            if (in_array(RefusalCode::tryFrom($sent->error->code), ShowSessionReviewLink::ENDED, true)) {
                $this->tokens->forget($sessionReviewId, $type);
            }

            return $this->outcome->refusedShown($request, SessionReviewForm::atQuestions($this->refusals->forPerson($sent, 'submitSessionReview'), $submit['keys']), SessionReviewForm::FORM, $page);
        }
        $this->tokens->forget($sessionReviewId, $type);
        $this->session->put(ShowSessionReviewLink::SENT, $sessionReviewId);

        return $this->outcome->showKept($page);
    }
}
