<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\ClassReviews;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Kit\FileUploads;
use App\Support\Portal\ClassReviewPictureWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Add picture on the person's page of their review (docs/design.md EVT-47), from its form
 * ({@see ShowAddClassReviewPicture}), opened in the modal: the picture chosen or taken, sent to the API with the
 * form's idempotency key, so a second press adds it once. The card is drawn again; a refusal goes back to the
 * form in the server's words, the key kept.
 */
final readonly class AddClassReviewPicture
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
     * @param  string  $eventRegistrationId  The registration, from the path.
     * @param  string  $classReviewId  Its review, from the path.
     */
    public function __invoke(Request $request, string $eventRegistrationId, string $classReviewId): RedirectResponse
    {
        $back = $this->urls->route('portal.classReview.show', ['eventRegistrationId' => $eventRegistrationId]);
        $key = FormInput::filled($request, IdempotencyKeys::FIELD) ?? $this->keys->forForm($request, ClassReviewPictureWords::FORM);
        $upload = $this->uploads->read($request->files->get(ClassReviewPictureWords::FILE_FIELD), 'Choose a picture to add.');
        $added = $upload->fault !== null
            ? new Refusal(new RefusalError(RefusalCode::InvalidArgument->value, $upload->fault, 'The picture form carried no file that was uploaded whole.', [], null, null, null, null, null, null, null, null, null, null, null, null))
            : $this->api->addClassReviewPicture($classReviewId, $upload->bytes, $key);
        if ($added instanceof Refusal) {
            $form = $this->urls->route('portal.classReview.pictures.new', ['eventRegistrationId' => $eventRegistrationId, 'classReviewId' => $classReviewId]);

            return $this->outcome->refusedShown($request, $this->refusals->forPerson($added, 'addClassReviewPicture'), ClassReviewPictureWords::FORM, $form, [IdempotencyKeys::FIELD => $key]);
        }

        return $this->outcome->shown($request, $back, ShowClassReview::PICTURES);
    }
}
