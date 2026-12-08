<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\ClassReviews;

use App\ApiClient\ApiPool;
use App\ApiClient\ClassReviewPicture;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Portal\PortalAnswers;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use App\Support\Portal\ClassReviewForm;
use App\Support\Portal\ClassReviewPictureWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /portal/registrations/{eventRegistrationId}/review`: the person's page of the review their
 * registration was asked for (docs/design.md EVT-47, POR-8), which My registrations leads to, read with
 * their own token: the registration (`readEventRegistration`), then the review it names (`readClassReview`).
 * It says "Review: <class>" with the class's day and the words that say the review is confidential, and
 * its one card ({@see self::CARD}) holds, while the review is open, the same form as the page its link
 * opens ({@see ClassReviewForm}), with Send review; once it is sent, each question with its answer and,
 * where the words may be quoted, Withdraw permission to quote behind an "are you sure" box; once it closed
 * unanswered, the day it closed. A registration whose class asked no review is not found; any other refusal
 * is drawn in the server's words.
 */
final readonly class ShowClassReview
{
    /** The page's title where the review could not be read. */
    public const string TITLE = 'Review';

    /** The card the page's presses redraw (public/assets/parts.js): the form, or the answers once sent. */
    public const string CARD = 'classReviewCard';

    /** The card of the review's pictures, which Add picture and Remove redraw. */
    public const string PICTURES = 'classReviewPictures';

    /** The name of the form that withdraws the permission to quote, as its refusal names it. */
    public const string QUOTE_FORM = 'classReviewQuote';

    /** What the box that withdraws the permission to quote says. */
    public const string WITHDRAW_WORDS = 'We will no longer quote your comments. This can\'t be undone.';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads.
     * @param  OrganizationTime  $organization  The organization's name and time zone.
     * @param  PortalAnswers  $answers  The page when a read is refused.
     * @param  Session  $session  What the last press left.
     * @param  UrlGenerator  $urls  The presses' addresses.
     * @param  Factory  $views  Blade.
     * @param  IdempotencyKeys  $keys  The key Add picture sends, kept across a refusal.
     * @param  ClockInterface  $clock  Now, against which the review is still open to pictures.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private OrganizationTime $organization,
        private PortalAnswers $answers,
        private Session $session,
        private UrlGenerator $urls,
        private Factory $views,
        private IdempotencyKeys $keys,
        private ClockInterface $clock,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last press left.
     * @param  string  $eventRegistrationId  The registration, from the path.
     *
     * @throws NotFoundHttpException When the registration's class asked no review.
     */
    public function __invoke(Request $request, string $eventRegistrationId): Response
    {
        $this->access->token();
        $registration = $this->pool->readEventRegistration($eventRegistrationId)->answer();
        if ($registration instanceof Refusal) {
            return $this->answers->refusedPage($registration, 'readEventRegistration', self::TITLE);
        }
        if ($registration->classReview === null) {
            throw new NotFoundHttpException;
        }
        $review = $this->pool->readClassReview($registration->classReview->id)->answer();
        if ($review instanceof Refusal) {
            return $this->answers->refusedPage($review, 'readClassReview', self::TITLE);
        }
        $zone = $this->organization->zone();
        $at = ['eventRegistrationId' => $eventRegistrationId, 'classReviewId' => $review->id];
        $faults = FormFaults::fromSession($this->session);

        return new Response($this->views->make('portal.classReviews.show', [
            'review' => $review,
            'title' => ClassReviewForm::title($review),
            'day' => ClassReviewForm::day($review->event->startsAt, $zone),
            'confidential' => ClassReviewForm::confidential($this->organization->name()),
            'open' => ClassReviewForm::open($review),
            'closedWords' => ClassReviewForm::endedWords($review, (string) ClassReviewForm::day($review->closesAt, $zone)),
            'send' => $this->urls->route('portal.classReview.send', $at),
            'withdraw' => $this->urls->route('portal.classReview.withdraw', $at),
            'etag' => RecordTags::forForm($request, ClassReviewForm::FORM, $review->etag),
            'faults' => $faults,
            'organization' => $this->organization->name(),
            'picturesOpen' => ClassReviewPictureWords::stillOpen($review, $this->clock->now()),
            'addPicture' => $this->urls->route('portal.classReview.pictures.add', $at),
            'newPicture' => $this->urls->route('portal.classReview.pictures.new', $at),
            'pictureKey' => $this->keys->forForm($request, ClassReviewPictureWords::FORM),
            'pictureRefusal' => $faults->refusalFor(ClassReviewPictureWords::FORM),
            'removePicture' => fn (ClassReviewPicture $picture): string => $this->urls->route('portal.classReview.pictures.remove', [...$at, 'classReviewPictureId' => $picture->id]),
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }
}
