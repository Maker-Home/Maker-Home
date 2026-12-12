<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\ClassReviews;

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
use App\Support\Portal\ClassReviewPictureWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * Add picture on the page a review's link opens (docs/design.md EVT-47, SEC-32): the picture chosen, sent with
 * the link's token and the form's idempotency key, while the review is open and unsent, from its form
 * ({@see ShowAddClassReviewLinkPicture}), opened in the modal. The card is drawn again; a refusal goes back to the
 * form in the server's words, the key kept. A link that no longer works leads to
 * the page that says so.
 */
final readonly class AddClassReviewLinkPicture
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
     * @param  string  $classReviewId  The review the link is for.
     */
    public function __invoke(Request $request, string $classReviewId): RedirectResponse
    {
        $page = $this->urls->route('classReviewLinks.show', ['classReviewId' => $classReviewId], false);
        $type = SinglePurposeLinkType::ClassReview->value;
        $token = $this->tokens->tokenFor($classReviewId, $type, $this->clock->now()->getTimestamp());
        if ($token === null) {
            return $this->outcome->showKept($page);
        }
        $key = FormInput::filled($request, IdempotencyKeys::FIELD) ?? $this->keys->forForm($request, ClassReviewPictureWords::FORM);
        $upload = $this->uploads->read($request->files->get(ClassReviewPictureWords::FILE_FIELD), 'Choose a picture to add.');
        $added = $upload->fault !== null
            ? new Refusal(new RefusalError(RefusalCode::InvalidArgument->value, $upload->fault, 'The picture form carried no file that was uploaded whole.', [], null, null, null, null, null, null, null, null, null, null, null, null))
            : $this->links->client($token)->addClassReviewPicture($classReviewId, $upload->bytes, $key);
        if ($added instanceof Refusal) {
            if (SendClassReviewLink::spent($added)) {
                $this->tokens->forget($classReviewId, $type);

                return $this->outcome->showKept($this->urls->route('classReviewLinks.notWorking', [], false));
            }

            $form = $this->urls->route('classReviewLinks.pictures.new', ['classReviewId' => $classReviewId], false);

            return $this->outcome->refusedShown($request, $this->refusals->forPerson($added, 'addClassReviewPicture'), ClassReviewPictureWords::FORM, $form, [IdempotencyKeys::FIELD => $key]);
        }

        return $this->outcome->shown($request, $page, ShowClassReviewLink::PICTURES);
    }
}
