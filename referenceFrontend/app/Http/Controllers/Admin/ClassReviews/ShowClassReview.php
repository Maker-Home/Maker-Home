<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ClassReviews;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormFaults;
use App\Support\Portal\ClassReviewForm;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/classReviews/{classReviewId}`: one class review as an admin reads it (docs/design.md EVT-47,
 * readClassReview), a record to read that the list of reviews opens in the modal and that stands as a page
 * of its own by its address: who wrote it, the class with its day, the course, where it stands and when it
 * was asked, answered and closes, then every question with its answer and whether the words may be quoted.
 * Nothing on it is changed. A refusal is the refused page.
 */
final readonly class ShowClassReview
{
    /** The section of the review's pictures, which Approve and Delete redraw. */
    public const string PICTURES = 'adminClassReviewPictures';

    /** The name of the presses on a picture, as their refusal names them. */
    public const string PICTURES_FORM = 'classReviewPictures';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads.
     * @param  AdminResponses  $responses  The page when the API refuses.
     * @param  OrganizationTime  $organization  The organization's time zone.
     * @param  UrlGenerator  $urls  The list, which Close leads to.
     * @param  Factory  $views  Blade.
     * @param  Session  $session  What the last press left.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private AdminResponses $responses,
        private OrganizationTime $organization,
        private UrlGenerator $urls,
        private Factory $views,
        private Session $session,
    ) {}

    /**
     * The page.
     *
     * @param  string  $classReviewId  The review, from the path.
     */
    public function __invoke(string $classReviewId): Response
    {
        $this->access->token();
        $review = $this->pool->readClassReview($classReviewId)->answer();
        if ($review instanceof Refusal) {
            return $this->responses->refusedPage($review, 'readClassReview', ListClassReviews::TITLE);
        }

        return new Response($this->views->make('admin.classReviews.show', [
            'review' => $review,
            'title' => ClassReviewForm::title($review),
            'day' => ClassReviewForm::day($review->event->startsAt, $this->organization->zone()),
            'back' => $this->urls->route(ClassReviewList::ROUTE),
            'pictureRefusal' => FormFaults::fromSession($this->session)->refusalFor(self::PICTURES_FORM),
        ])->render());
    }
}
