<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Reviews;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Kit\FileUploads;
use App\Support\Portal\SessionReviewPictureWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Add picture on the person's page of their review (docs/design.md EVT-47), from its form
 * ({@see ShowAddSessionReviewPicture}), opened in the modal: the picture chosen or taken, sent to the API with the
 * form's idempotency key, so a second press adds it once. The card is drawn again; a refusal goes back to the
 * form in the server's words, the key kept.
 */
final readonly class AddSessionReviewPicture
{
    /**
     * @param  ApiClient  $api  The API, as the person.
     * @param  IdempotencyKeys  $keys  A fresh key, where the press sent none.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  FormOutcome  $outcome  How the press is answered: the one path.
     * @param  UrlGenerator  $urls  The review's page.
     * @param  FileUploads  $uploads  The picture, as it arrived.
     */
    public function __construct(
        private ApiClient $api,
        private IdempotencyKeys $keys,
        private RefusalsForPeople $refusals,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private FileUploads $uploads,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The press, with the picture and its idempotency key.
     * @param  string  $registrationId  The registration, from the path.
     * @param  string  $sessionReviewId  Its review, from the path.
     */
    public function __invoke(Request $request, string $registrationId, string $sessionReviewId): RedirectResponse
    {
        $back = $this->urls->route('portal.sessionReview.show', ['registrationId' => $registrationId]);
        $key = FormInput::filled($request, IdempotencyKeys::FIELD) ?? $this->keys->forForm($request, SessionReviewPictureWords::FORM);
        $upload = $this->uploads->read($request->files->get(SessionReviewPictureWords::FILE_FIELD), 'Choose a picture to add.');
        $added = $upload->fault !== null
            ? new Refusal(new RefusalError(RefusalCode::InvalidArgument->value, $upload->fault, 'The picture form carried no file that was uploaded whole.', [], null, null, null, null, null, null, null, null, null, null, null, null))
            : $this->api->addSessionReviewPicture($sessionReviewId, $upload->bytes, $key);
        if ($added instanceof Refusal) {
            $form = $this->urls->route('portal.sessionReview.pictures.new', ['registrationId' => $registrationId, 'sessionReviewId' => $sessionReviewId]);

            return $this->outcome->refusedShown($request, $this->refusals->forPerson($added, 'addSessionReviewPicture'), SessionReviewPictureWords::FORM, $form, [IdempotencyKeys::FIELD => $key]);
        }

        return $this->outcome->shown($request, $back, ShowSessionReview::PICTURES);
    }
}
