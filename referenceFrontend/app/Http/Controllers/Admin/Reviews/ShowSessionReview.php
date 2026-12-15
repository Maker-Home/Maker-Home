<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Reviews;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormFaults;
use App\Support\Portal\SessionReviewForm;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/reviews/{sessionReviewId}`: one session review as an admin reads it (docs/design.md EVT-47,
 * readSessionReview), a record to read that the list of reviews opens in the modal and that stands as a page
 * of its own by its address: who wrote it, the class with its day, the program, where it stands and when it
 * was asked, answered and closes, then every question with its answer and whether the words may be quoted.
 * Nothing on it is changed. A refusal is the refused page.
 */
final readonly class ShowSessionReview
{
    /** The section of the review's pictures, which Approve and Delete redraw. */
    public const string PICTURES = 'adminSessionReviewPictures';

    /** The name of the presses on a picture, as their refusal names them. */
    public const string PICTURES_FORM = 'sessionReviewPictures';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads.
     * @param  AdminResponses  $responses  The page when the API refuses.
     * @param  OrganizationTime  $organization  The organization's time zone.
     * @param  UrlGenerator  $urls  The list, which Close leads to.
     * @param  Factory  $views  Blade.
     * @param  Session  $sessionStore  What the last press left.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private AdminResponses $responses,
        private OrganizationTime $organization,
        private UrlGenerator $urls,
        private Factory $views,
        private Session $sessionStore,
    ) {}

    /**
     * The page.
     *
     * @param  string  $sessionReviewId  The review, from the path.
     */
    public function __invoke(string $sessionReviewId): Response
    {
        $this->access->token();
        $review = $this->pool->readSessionReview($sessionReviewId)->answer();
        if ($review instanceof Refusal) {
            return $this->responses->refusedPage($review, 'readSessionReview', ListSessionReviews::TITLE);
        }

        return new Response($this->views->make('admin.reviews.show', [
            'review' => $review,
            'title' => SessionReviewForm::title($review),
            'day' => SessionReviewForm::day($review->session->startsAt, $this->organization->zone()),
            'back' => $this->urls->route(SessionReviewList::ROUTE),
            'pictureRefusal' => FormFaults::fromSession($this->sessionStore)->refusalFor(self::PICTURES_FORM),
        ])->render());
    }
}
