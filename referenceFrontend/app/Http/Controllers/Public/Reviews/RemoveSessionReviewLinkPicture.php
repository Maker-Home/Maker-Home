<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Reviews;

use App\ApiClient\Refusal;
use App\ApiClient\SinglePurposeLinkType;
use App\Services\Admin\FormOutcome;
use App\Services\Links\LinkApi;
use App\Services\Links\LinkTokens;
use App\Support\Portal\SessionReviewPictureWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * Remove on a picture of the page a review's link opens (docs/design.md EVT-47, SEC-32), behind the kit's
 * "are you sure" box, with the link's token, while the review is open and unsent. The card is drawn again in
 * place; a refusal is drawn in it. A link that no longer works leads to the page that says so.
 */
final readonly class RemoveSessionReviewLinkPicture
{
    /**
     * @param  LinkApi  $links  The API with the link's token.
     * @param  LinkTokens  $tokens  The link's token.
     * @param  FormOutcome  $outcome  How the press is answered: the one path.
     * @param  ClockInterface  $clock  Now.
     * @param  UrlGenerator  $urls  The pages.
     */
    public function __construct(
        private LinkApi $links,
        private LinkTokens $tokens,
        private FormOutcome $outcome,
        private ClockInterface $clock,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The press.
     * @param  string  $sessionReviewId  The review the link is for.
     * @param  string  $sessionReviewPictureId  The picture, from the path.
     */
    public function __invoke(Request $request, string $sessionReviewId, string $sessionReviewPictureId): RedirectResponse
    {
        $page = $this->urls->route('sessionReviewLinks.show', ['sessionReviewId' => $sessionReviewId], false);
        $type = SinglePurposeLinkType::SessionReview->value;
        $token = $this->tokens->tokenFor($sessionReviewId, $type, $this->clock->now()->getTimestamp());
        if ($token === null) {
            return $this->outcome->showKept($page);
        }
        $removed = $this->links->client($token)->removeSessionReviewPicture($sessionReviewId, $sessionReviewPictureId);
        if ($removed instanceof Refusal) {
            if (SendSessionReviewLink::spent($removed)) {
                $this->tokens->forget($sessionReviewId, $type);

                return $this->outcome->showKept($this->urls->route('sessionReviewLinks.notWorking', [], false));
            }

            return $this->outcome->refused($request, $removed, 'removeSessionReviewPicture', SessionReviewPictureWords::FORM, $page);
        }

        return $this->outcome->shown($request, $page, ShowSessionReviewLink::PICTURES);
    }
}
