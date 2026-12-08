<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\ClassReviews;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Portal\ClassReviewPictureWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Remove on a picture of the person's review (docs/design.md EVT-47), behind the kit's "are you sure" box: the
 * picture is gone, from the course's page too. The card is drawn again in place; a refusal is drawn in it.
 */
final readonly class RemoveClassReviewPicture
{
    /**
     * @param  ApiClient  $api  The API, as the person.
     * @param  FormOutcome  $outcome  How the press is answered: the one path.
     * @param  UrlGenerator  $urls  The review's page.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The press.
     * @param  string  $eventRegistrationId  The registration, from the path.
     * @param  string  $classReviewId  Its review, from the path.
     * @param  string  $classReviewPictureId  The picture, from the path.
     */
    public function __invoke(Request $request, string $eventRegistrationId, string $classReviewId, string $classReviewPictureId): RedirectResponse
    {
        $back = $this->urls->route('portal.classReview.show', ['eventRegistrationId' => $eventRegistrationId]);
        $removed = $this->api->removeClassReviewPicture($classReviewId, $classReviewPictureId);
        if ($removed instanceof Refusal) {
            return $this->outcome->refused($request, $removed, 'removeClassReviewPicture', ClassReviewPictureWords::FORM, $back);
        }

        return $this->outcome->shown($request, $back, ShowClassReview::PICTURES);
    }
}
