<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Reviews;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\ApiClient\SessionReviewPicture;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Portal\PortalResponses;
use App\Support\Admin\FormFaults;
use App\Support\Admin\RecordTags;
use App\Support\Portal\SessionReviewForm;
use App\Support\Portal\SessionReviewPictureWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /portal/registrations/{registrationId}/review`: the person's page of the review their
 * registration was asked for (docs/design.md EVT-47, POR-8), which My registrations leads to, read with
 * their own token: the registration (`readRegistration`), then the review it names (`readSessionReview`).
 * It says "Review: <class>" with the class's day and the words that say the review is confidential, and
 * its one card ({@see self::CARD}) holds, while the review is open, the same form as the page its link
 * opens ({@see SessionReviewForm}), with Send review; once it is sent, each question with its answer and,
 * where the words may be quoted, Withdraw permission to quote behind an "are you sure" box; once it closed
 * unanswered, the day it closed. A registration whose class asked no review is not found; any other refusal
 * is drawn in the server's words.
 */
final readonly class ShowSessionReview
{
    /** The page's title where the review could not be read. */
    public const string TITLE = 'Review';

    /** The card the page's presses redraw (public/assets/parts.js): the form, or the answers once sent. */
    public const string CARD = 'sessionReviewCard';

    /** The card of the review's pictures, which Add picture and Remove redraw. */
    public const string PICTURES = 'sessionReviewPictures';

    /** The name of the form that withdraws the permission to quote, as its refusal names it. */
    public const string QUOTE_FORM = 'sessionReviewQuote';

    /** What the box that withdraws the permission to quote says. */
    public const string WITHDRAW_WORDS = 'We will no longer quote your comments. This can\'t be undone.';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads.
     * @param  OrganizationTime  $organization  The organization's name and time zone.
     * @param  PortalResponses  $responses  The page when a read is refused.
     * @param  Session  $sessionStore  What the last press left.
     * @param  UrlGenerator  $urls  The presses' addresses.
     * @param  Factory  $views  Blade.
     * @param  ClockInterface  $clock  Now, against which the review is still open to pictures.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private OrganizationTime $organization,
        private PortalResponses $responses,
        private Session $sessionStore,
        private UrlGenerator $urls,
        private Factory $views,
        private ClockInterface $clock,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last press left.
     * @param  string  $registrationId  The registration, from the path.
     *
     * @throws NotFoundHttpException When the registration's class asked no review.
     */
    public function __invoke(Request $request, string $registrationId): Response
    {
        $this->access->token();
        $registration = $this->pool->readRegistration($registrationId)->answer();
        if ($registration instanceof Refusal) {
            return $this->responses->refusedPage($registration, 'readRegistration', self::TITLE);
        }
        if ($registration->sessionReview === null) {
            throw new NotFoundHttpException;
        }
        $review = $this->pool->readSessionReview($registration->sessionReview->id)->answer();
        if ($review instanceof Refusal) {
            return $this->responses->refusedPage($review, 'readSessionReview', self::TITLE);
        }
        $zone = $this->organization->zone();
        $at = ['registrationId' => $registrationId, 'sessionReviewId' => $review->id];
        $faults = FormFaults::fromSession($this->sessionStore);

        return new Response($this->views->make('portal.reviews.show', [
            'review' => $review,
            'title' => SessionReviewForm::title($review),
            'day' => SessionReviewForm::day($review->session->startsAt, $zone),
            'confidential' => SessionReviewForm::confidential($this->organization->name()),
            'open' => SessionReviewForm::open($review),
            'closedWords' => SessionReviewForm::endedWords($review, (string) SessionReviewForm::day($review->closesAt, $zone)),
            'send' => $this->urls->route('portal.sessionReview.send', $at),
            'withdraw' => $this->urls->route('portal.sessionReview.withdraw', $at),
            'etag' => RecordTags::forForm($request, SessionReviewForm::FORM, $review->etag),
            'faults' => $faults,
            'organization' => $this->organization->name(),
            'picturesOpen' => SessionReviewPictureWords::stillOpen($review, $this->clock->now()),
            'newPicture' => $this->urls->route('portal.sessionReview.pictures.new', $at),
            'pictureRefusal' => $faults->refusalFor(SessionReviewPictureWords::FORM),
            'removePicture' => fn (SessionReviewPicture $picture): string => $this->urls->route('portal.sessionReview.pictures.remove', [...$at, 'sessionReviewPictureId' => $picture->id]),
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }
}
