<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Reviews;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Delete on a picture of the admin's review page (docs/design.md EVT-47), behind the kit's "are you sure" box:
 * the picture is gone, from the program's page too. The section Pictures is drawn again in place; a refusal is
 * drawn in it.
 */
final readonly class RemoveSessionReviewPicture
{
    /**
     * @param  ApiClient  $api  The API, as the admin.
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
     * @param  string  $sessionReviewId  The review, from the path.
     * @param  string  $sessionReviewPictureId  The picture, from the path.
     */
    public function __invoke(Request $request, string $sessionReviewId, string $sessionReviewPictureId): RedirectResponse
    {
        $back = $this->urls->route('admin.reviews.show', ['sessionReviewId' => $sessionReviewId]);
        $removed = $this->api->removeSessionReviewPicture($sessionReviewId, $sessionReviewPictureId);
        if ($removed instanceof Refusal) {
            return $this->outcome->refused($request, $removed, 'removeSessionReviewPicture', ShowSessionReview::PICTURES_FORM, $back);
        }

        return $this->outcome->shown($request, $back, ShowSessionReview::PICTURES);
    }
}
