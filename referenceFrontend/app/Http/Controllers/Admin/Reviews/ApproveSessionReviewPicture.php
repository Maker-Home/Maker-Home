<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Reviews;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Approve on a picture of the admin's review page (docs/design.md EVT-47, POR-8): from the version of the picture
 * the page was drawn from, so the program's page shows the picture. The section Pictures is drawn again in place;
 * a refusal is drawn in it in the server's words.
 */
final readonly class ApproveSessionReviewPicture
{
    /**
     * @param  ApiClient  $api  The API, as the admin.
     * @param  IdempotencyKeys  $keys  The press's key, so a second press approves once.
     * @param  FormOutcome  $outcome  How the press is answered: the one path.
     * @param  UrlGenerator  $urls  The review's page.
     */
    public function __construct(
        private ApiClient $api,
        private IdempotencyKeys $keys,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The press, with the picture's version tag.
     * @param  string  $sessionReviewId  The review, from the path.
     * @param  string  $sessionReviewPictureId  The picture, from the path.
     */
    public function __invoke(Request $request, string $sessionReviewId, string $sessionReviewPictureId): RedirectResponse
    {
        $back = $this->urls->route('admin.reviews.show', ['sessionReviewId' => $sessionReviewId]);
        $etag = RecordTags::sent($request, $sessionReviewPictureId);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'approveSessionReviewPicture', ShowSessionReview::PICTURES_FORM, $back);
        }
        $approved = $this->api->approveSessionReviewPicture($sessionReviewId, $sessionReviewPictureId, $etag, $this->keys->forForm($request, ShowSessionReview::PICTURES_FORM));
        if ($approved instanceof Refusal) {
            return $this->outcome->refused($request, $approved, 'approveSessionReviewPicture', ShowSessionReview::PICTURES_FORM, $back);
        }

        return $this->outcome->shown($request, $back, ShowSessionReview::PICTURES);
    }
}
