<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Reviews;

use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\ApiClient\SinglePurposeLinkType;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Services\Links\LinkApi;
use App\Services\Links\LinkTokens;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Kit\FileUploads;
use App\Support\Portal\SessionReviewPictureWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * Add picture on the page a review's link opens (docs/design.md EVT-47, SEC-32): the picture chosen, sent with
 * the link's token and the form's idempotency key, while the review is open and unsent, from its form
 * ({@see ShowAddSessionReviewLinkPicture}), opened in the modal. The card is drawn again; a refusal goes back to the
 * form in the server's words, the key kept. A link that no longer works leads to
 * the page that says so.
 */
final readonly class AddSessionReviewLinkPicture
{
    /**
     * @param  LinkApi  $links  The API with the link's token.
     * @param  LinkTokens  $tokens  The link's token.
     * @param  IdempotencyKeys  $keys  A fresh key, where the press sent none.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  FormOutcome  $outcome  How the press is answered: the one path.
     * @param  FileUploads  $uploads  The picture, as it arrived.
     * @param  ClockInterface  $clock  Now.
     * @param  UrlGenerator  $urls  The pages.
     */
    public function __construct(
        private LinkApi $links,
        private LinkTokens $tokens,
        private IdempotencyKeys $keys,
        private RefusalsForPeople $refusals,
        private FormOutcome $outcome,
        private FileUploads $uploads,
        private ClockInterface $clock,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The press, with the picture and its idempotency key.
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
        $key = FormInput::filled($request, IdempotencyKeys::FIELD) ?? $this->keys->forForm($request, SessionReviewPictureWords::FORM);
        $upload = $this->uploads->read($request->files->get(SessionReviewPictureWords::FILE_FIELD), 'Choose a picture to add.');
        $added = $upload->fault !== null
            ? new Refusal(new RefusalError(RefusalCode::InvalidArgument->value, $upload->fault, 'The picture form carried no file that was uploaded whole.', [], null, null, null, null, null, null, null, null, null, null, null, null))
            : $this->links->client($token)->addSessionReviewPicture($sessionReviewId, $upload->bytes, $key);
        if ($added instanceof Refusal) {
            if (SendSessionReviewLink::spent($added)) {
                $this->tokens->forget($sessionReviewId, $type);

                return $this->outcome->showKept($this->urls->route('sessionReviewLinks.notWorking', [], false));
            }

            $form = $this->urls->route('sessionReviewLinks.pictures.new', ['sessionReviewId' => $sessionReviewId], false);

            return $this->outcome->refusedShown($request, $this->refusals->forPerson($added, 'addSessionReviewPicture'), SessionReviewPictureWords::FORM, $form, [IdempotencyKeys::FIELD => $key]);
        }

        return $this->outcome->shown($request, $page, ShowSessionReviewLink::PICTURES);
    }
}
