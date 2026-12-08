<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\ClassReviews;

use App\ApiClient\ClassReviewPicture;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\SinglePurposeLinkType;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Links\LinkApi;
use App\Services\Links\LinkTokens;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use App\Support\Portal\ClassReviewForm;
use App\Support\Portal\ClassReviewPictureWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /classReviews/{classReviewId}`: the page a class review's link opens (docs/design.md EVT-47,
 * SEC-32), phone first, at reading width. With the link's token, never a signed-in person's, it reads that
 * one review (`readClassReview`) and shows "Review: <class>" with the class's day, the words that say the
 * review is confidential, the organization's questions and the fixed question whether the words may be
 * quoted ({@see ClassReviewForm}), and Send review, with the review's version tag. After Send it says the
 * review was sent, from what the press left in this browser's session, since the link then no longer
 * works; a press refused because the review was answered already or closed says so in the server's words,
 * with no form. A review read as answered says it was sent, and one read as closed says so. Where this
 * browser holds no token for the review, or a refusal of the read ends the link, it leads to the page that
 * says the link can't be used any more. Any other refusal (a server that is down, too many requests) is
 * drawn on the page in the server's words, and the token is kept.
 */
final readonly class ShowClassReviewLink
{
    /** Where the press keeps the review it sent, for this page once the link no longer works. */
    public const string SENT = 'classReviewLink.sent';

    /** The card of the review's pictures, which Add picture and Remove redraw. */
    public const string PICTURES = 'classReviewPictures';

    /** The refusals of a press that leave nothing to answer: the review was answered already, or closed. */
    public const array ENDED = [RefusalCode::AlreadyAnswered, RefusalCode::ReviewClosed];

    /**
     * @param  LinkApi  $links  The API with the link's token.
     * @param  LinkTokens  $tokens  The link's token.
     * @param  OrganizationTime  $organization  The organization's name and time zone.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  ClockInterface  $clock  Now.
     * @param  Session  $session  What the last press left.
     * @param  UrlGenerator  $urls  The page that says the link can't be used, and the form's address.
     * @param  Factory  $views  Blade.
     * @param  IdempotencyKeys  $keys  The key Add picture sends, kept across a refusal.
     */
    public function __construct(
        private LinkApi $links,
        private LinkTokens $tokens,
        private OrganizationTime $organization,
        private RefusalsForPeople $refusals,
        private ClockInterface $clock,
        private Session $session,
        private UrlGenerator $urls,
        private Factory $views,
        private IdempotencyKeys $keys,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $classReviewId  The review the link is for.
     */
    public function __invoke(Request $request, string $classReviewId): Response|RedirectResponse
    {
        if ($this->session->get(self::SENT) === $classReviewId) {
            return self::drawn($this->views, ['ended' => ClassReviewForm::SENT_WORDS]);
        }
        $faults = FormFaults::fromSession($this->session);
        $refused = $faults->refusalFor(ClassReviewForm::FORM);
        if ($refused !== null && in_array($refused->knownCode(), self::ENDED, true)) {
            return self::drawn($this->views, ['ended' => $refused->message]);
        }
        $type = SinglePurposeLinkType::ClassReview->value;
        $token = $this->tokens->tokenFor($classReviewId, $type, $this->clock->now()->getTimestamp());
        $review = $token === null ? null : $this->links->client($token)->readClassReview($classReviewId);
        if ($review instanceof Refusal && ! SendClassReviewLink::spent($review)) {
            return self::drawn($this->views, ['readRefusal' => $this->refusals->forPerson($review, 'readClassReview')]);
        }
        if ($review === null || $review instanceof Refusal) {
            $this->tokens->forget($classReviewId, $type);

            return new RedirectResponse($this->urls->route('classReviewLinks.notWorking', [], false), 303);
        }
        $zone = $this->organization->zone();
        if (! ClassReviewForm::open($review)) {
            $this->tokens->forget($classReviewId, $type);

            return self::drawn($this->views, ['ended' => ClassReviewForm::endedWords($review, (string) ClassReviewForm::day($review->closesAt, $zone))]);
        }

        return self::drawn($this->views, [
            'review' => $review,
            'title' => ClassReviewForm::title($review),
            'day' => ClassReviewForm::day($review->event->startsAt, $zone),
            'confidential' => ClassReviewForm::confidential($this->organization->name()),
            'action' => $this->urls->route('classReviewLinks.send', ['classReviewId' => $classReviewId], false),
            'etag' => RecordTags::forForm($request, ClassReviewForm::FORM, $review->etag),
            'faults' => $faults,
            'organization' => $this->organization->name(),
            'addPicture' => $this->urls->route('classReviewLinks.pictures.add', ['classReviewId' => $classReviewId], false),
            'newPicture' => $this->urls->route('classReviewLinks.pictures.new', ['classReviewId' => $classReviewId], false),
            'pictureKey' => $this->keys->forForm($request, ClassReviewPictureWords::FORM),
            'pictureRefusal' => $faults->refusalFor(ClassReviewPictureWords::FORM),
            'removePicture' => fn (ClassReviewPicture $picture): string => $this->urls->route('classReviewLinks.pictures.remove', ['classReviewId' => $classReviewId, 'classReviewPictureId' => $picture->id], false),
            'pictureSrc' => fn (ClassReviewPicture $picture): string => $this->urls->route('classReviewLinks.pictures.show', ['classReviewId' => $classReviewId, 'classReviewPictureId' => $picture->id], false),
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
        return new Response($views->make('public.classReviews.show', [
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
            'addPicture' => '',
            'newPicture' => '',
            'pictureKey' => '',
            'pictureRefusal' => null,
            'removePicture' => null,
            'pictureSrc' => null,
            ...$values,
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }
}
