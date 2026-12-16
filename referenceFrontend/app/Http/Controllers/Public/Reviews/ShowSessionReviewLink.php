<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Reviews;

use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\SessionReviewPicture;
use App\ApiClient\SinglePurposeLinkType;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Links\LinkApi;
use App\Services\Links\LinkTokens;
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

/**
 * `GET /session-reviews/{sessionReviewId}`: the page a session review's link opens (docs/design.md EVT-47,
 * SEC-32), phone first, at reading width. With the link's token, never a signed-in person's, it reads that one
 * review (`readSessionReview`) and shows "Review: <class>" with the class's day, the words that say the review
 * is confidential, the organization's questions and the fixed question whether the words may be quoted
 * ({@see SessionReviewForm}), and Send review, with the review's version tag. After Send it says the review
 * was sent, from what the press left in this browser's session, since the link then no longer works; a press
 * refused because the review was answered already or closed says so in the server's words, with no form. A
 * review read as answered says it was sent, and one read as closed says so. Where this browser holds no token
 * for the review, or a refusal of the read ends the link, it draws at this address the page that says the link
 * can't be used any more. Any other refusal (a server that is down, too many requests) is drawn on the page in
 * the server's words, and the token is kept.
 */
final readonly class ShowSessionReviewLink
{
    /** Where the press keeps the review it sent, for this page once the link no longer works. */
    public const string SENT = 'sessionReviewLink.sent';

    /** The card of the review's pictures, which Add picture and Remove redraw. */
    public const string PICTURES = 'sessionReviewPictures';

    /** The refusals of a press that leave nothing to answer: the review was answered already, or closed. */
    public const array ENDED = [RefusalCode::AlreadyAnswered, RefusalCode::ReviewClosed];

    /**
     * @param  LinkApi  $links  The API with the link's token.
     * @param  LinkTokens  $tokens  The link's token.
     * @param  OrganizationTime  $organization  The organization's name and time zone.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  ClockInterface  $clock  Now.
     * @param  Session  $sessionStore  What the last press left.
     * @param  UrlGenerator  $urls  The form's address.
     * @param  ShowSessionReviewLinkNotWorking  $notWorking  The page that says the link can't be used, drawn at this address.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private LinkApi $links,
        private LinkTokens $tokens,
        private OrganizationTime $organization,
        private RefusalsForPeople $refusals,
        private ClockInterface $clock,
        private Session $sessionStore,
        private UrlGenerator $urls,
        private ShowSessionReviewLinkNotWorking $notWorking,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $sessionReviewId  The review the link is for.
     */
    public function __invoke(Request $request, string $sessionReviewId): Response
    {
        if ($this->sessionStore->get(self::SENT) === $sessionReviewId) {
            return self::drawn($this->views, ['ended' => SessionReviewForm::SENT_WORDS]);
        }
        $faults = FormFaults::fromSession($this->sessionStore);
        $refused = $faults->refusalFor(SessionReviewForm::FORM);
        if ($refused !== null && in_array($refused->knownCode(), self::ENDED, true)) {
            return self::drawn($this->views, ['ended' => $refused->message]);
        }
        $type = SinglePurposeLinkType::SessionReview->value;
        $token = $this->tokens->tokenFor($sessionReviewId, $type, $this->clock->now()->getTimestamp());
        $review = $token === null ? null : $this->links->client($token)->readSessionReview($sessionReviewId);
        if ($review instanceof Refusal && ! SendSessionReviewLink::spent($review)) {
            return self::drawn($this->views, ['readRefusal' => $this->refusals->forPerson($review, 'readSessionReview')]);
        }
        if ($review === null || $review instanceof Refusal) {
            $this->tokens->forget($sessionReviewId, $type);

            return ($this->notWorking)();
        }
        $zone = $this->organization->zone();
        if (! SessionReviewForm::open($review)) {
            $this->tokens->forget($sessionReviewId, $type);

            return self::drawn($this->views, ['ended' => SessionReviewForm::endedWords($review, (string) SessionReviewForm::day($review->closesAt, $zone))]);
        }

        return self::drawn($this->views, [
            'review' => $review,
            'title' => SessionReviewForm::title($review),
            'day' => SessionReviewForm::day($review->session->startsAt, $zone),
            'confidential' => SessionReviewForm::confidential($this->organization->name()),
            'action' => $this->urls->route('sessionReviewLinks.send', ['sessionReviewId' => $sessionReviewId], false),
            'etag' => RecordTags::forForm($request, SessionReviewForm::FORM, $review->etag),
            'faults' => $faults,
            'organization' => $this->organization->name(),
            'newPicture' => $this->urls->route('sessionReviewLinks.pictures.new', ['sessionReviewId' => $sessionReviewId], false),
            'pictureRefusal' => $faults->refusalFor(SessionReviewPictureWords::FORM),
            'removePicture' => fn (SessionReviewPicture $picture): string => $this->urls->route('sessionReviewLinks.pictures.remove', ['sessionReviewId' => $sessionReviewId, 'sessionReviewPictureId' => $picture->id], false),
            'pictureSrc' => fn (SessionReviewPicture $picture): string => $this->urls->route('sessionReviewLinks.pictures.show', ['sessionReviewId' => $sessionReviewId, 'sessionReviewPictureId' => $picture->id], false),
        ]);
    }

    /**
     * The page, which keeps nothing and sends no referrer.
     *
     * @param  Factory  $views  Blade.
     * @param  array<string, mixed>  $values  What the view draws.
     */
    public static function drawn(Factory $views, array $values): Response
    {
        return new Response($views->make('public.reviews.show', [
            'review' => null,
            'title' => 'Review',
            'day' => null,
            'confidential' => '',
            'ended' => null,
            'readRefusal' => null,
            'action' => '',
            'etag' => '',
            'faults' => new FormFaults,
            'organization' => '',
            'newPicture' => '',
            'pictureRefusal' => null,
            'removePicture' => null,
            'pictureSrc' => null,
            ...$values,
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }
}
