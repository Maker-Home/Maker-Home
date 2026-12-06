<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\ClassReviews;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeClassReviewRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /portal/registrations/{eventRegistrationId}/review/{classReviewId}`: Withdraw permission to quote,
 * from the "are you sure" box on the person's page of their review (docs/design.md EVT-47,
 * `changeClassReview` with `quotable` false, which takes false alone), with the review's version tag. It
 * acts in place: the card is drawn again, saying No and offering nothing more
 * ({@see ShowClassReview::CARD}). A refusal is drawn in the card in the server's words.
 */
final readonly class WithdrawQuotePermission
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  How the write is answered.
     * @param  UrlGenerator  $urls  The page.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Withdraw it.
     *
     * @param  Request  $request  The box's form, with the version tag.
     * @param  string  $eventRegistrationId  The registration, from the path.
     * @param  string  $classReviewId  Its review, from the path.
     */
    public function __invoke(Request $request, string $eventRegistrationId, string $classReviewId): RedirectResponse
    {
        $page = $this->urls->route('portal.classReview.show', ['eventRegistrationId' => $eventRegistrationId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeClassReview', ShowClassReview::QUOTE_FORM, $page);
        }
        $changed = $this->api->changeClassReview($classReviewId, new ChangeClassReviewRequest(false), $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeClassReview', ShowClassReview::QUOTE_FORM, $page);
        }

        return $this->outcome->shown($request, $page, ShowClassReview::CARD);
    }
}
