<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Registrations\ShowRegistrations;
use App\Http\Controllers\Portal\Reviews\ShowSessionReview;
use App\Http\Middleware\RespondToModal;
use App\Support\Portal\SessionReviewForm;
use App\Support\Portal\SessionReviewPictureWords;
use Illuminate\Http\UploadedFile;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;
use Tests\Support\PricingLevelAnswers;
use Tests\Support\SessionReviewAnswers as R;

/**
 * A session review in the portal (docs/design.md EVT-47), with the client faked: My registrations offers
 * "Write a review" with the day it closes while the review is open, "Your review" once it is sent, and
 * nothing once it closed; the review's page sends the questions answered in place, the card then drawn
 * with the answers read back; Withdraw permission to quote sends `quotable` false with the review's tag
 * and redraws the card; and the card Pictures from the class adds a picture once and removes one, each in place.
 */
final class SessionReviewTest extends PortalTestCase
{
    /** The registration the review is of. */
    private const string REGISTRATION = 'RegistrationReviewed001';

    /** The review's page. */
    private const string PAGE = '/portal/registrations/'.self::REGISTRATION.'/review';

    /** The person stands on no waiting list, and has nothing coming up. */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/sessionWaitlistEntries', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/sessions', 200, A::list([]));
    }

    public function test_my_registrations_offers_write_a_review_while_open_your_review_once_sent_and_nothing_once_closed(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/registrations', 200, A::list([
            self::registration('RegistrationReviewed001', 'An open review', R::onRegistration()),
            self::registration('RegistrationReviewed002', 'A sent review', R::onRegistration('answered', true)),
            self::registration('RegistrationReviewed003', 'A closed review', R::onRegistration('closed')),
        ]));

        $part = InPlace::part((string) $this->get('/portal/registrations')->assertOk()->getContent(), ShowRegistrations::EARLIER);

        $this->assertStringContainsString('href="http://localhost/portal/registrations/RegistrationReviewed001/review" data-testid="writeReview">Write a review</a>', $part);
        $this->assertStringContainsString('data-testid="reviewCloses">closes Tuesday, January 29</span>', $part);
        $this->assertStringContainsString('href="http://localhost/portal/registrations/RegistrationReviewed002/review" data-testid="yourReview">Your review</a>', $part);
        $this->assertSame(1, substr_count($part, 'Write a review'), 'A closed review offers nothing.');
        $this->assertSame(1, substr_count($part, 'Your review'));
    }

    public function test_send_review_sends_what_was_answered_in_place_and_the_card_reads_the_answers_back(): void
    {
        $this->signInAsMember();
        $this->scriptPage(R::review());
        $page = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $this->assertStringContainsString(e(SessionReviewForm::confidential('Sample organization')), $page);
        $this->assertStringContainsString('data-mh-target="'.ShowSessionReview::CARD.'"', InPlace::part($page, ShowSessionReview::CARD));
        $this->api->respond('POST', '/api/v1/sessionReviews/'.R::REVIEW.'/submit', 200, R::answered());

        $this->call('POST', self::PAGE.'/'.R::REVIEW, ['etag' => R::TAG, 'questions' => ['overall' => 'scale', 'recommend' => 'yesNo', 'comments' => 'text'], 'answers' => ['overall' => '4', 'recommend' => 'yes', 'comments' => ''], 'quotable' => 'no'],
            [], [], InPlace::pressed(ShowSessionReview::CARD, url(self::PAGE)))->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, url(self::PAGE));

        $sent = $this->api->callsTo('POST', '/api/v1/sessionReviews/'.R::REVIEW.'/submit')[0];
        $this->assertSame(['answers' => [['key' => 'overall', 'rating' => 4], ['key' => 'recommend', 'yes' => true]], 'quotable' => false], $sent['body']);
        $this->assertSame(R::TAG, $sent['headers']['If-Match'] ?? null);
        $this->drawAfresh();
        $this->signInAsMember();
        $this->scriptPage(R::answered());
        $card = InPlace::part((string) $this->get(self::PAGE, InPlace::read(ShowSessionReview::CARD))->assertOk()->getContent(), ShowSessionReview::CARD);
        $this->assertStringContainsString(SessionReviewForm::SENT_WORDS, $card);
        $this->assertStringContainsString('data-testid="reviewAnswer-overall">Very good</dd>', $card);
        $this->assertStringContainsString('data-testid="reviewAnswer-comments">More time on the cutter.</dd>', $card);
        $this->assertStringNotContainsString('Send review', $card);
    }

    public function test_withdraw_permission_to_quote_sends_false_with_the_reviews_tag_and_redraws_the_card(): void
    {
        $this->signInAsMember();
        $this->scriptPage(R::answered());
        $card = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowSessionReview::CARD);
        $this->assertStringContainsString('Withdraw permission to quote', $card);
        $this->assertStringContainsString(ShowSessionReview::WITHDRAW_WORDS, $card);
        $this->api->respond('PATCH', '/api/v1/sessionReviews/'.R::REVIEW, 200, R::answered(['quotable' => false]));

        $this->call('PATCH', self::PAGE.'/'.R::REVIEW, ['etag' => R::TAG], [], [], InPlace::pressed(ShowSessionReview::CARD, url(self::PAGE)))->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, url(self::PAGE));

        $sent = $this->api->callsTo('PATCH', '/api/v1/sessionReviews/'.R::REVIEW)[0];
        $this->assertSame(['quotable' => false], $sent['body']);
        $this->assertSame(R::TAG, $sent['headers']['If-Match'] ?? null);
        $this->drawAfresh();
        $this->signInAsMember();
        $this->scriptPage(R::answered(['quotable' => false]));
        $card = InPlace::part((string) $this->get(self::PAGE, InPlace::read(ShowSessionReview::CARD))->assertOk()->getContent(), ShowSessionReview::CARD);
        $this->assertStringContainsString('data-testid="reviewAnswerQuotable">No</dd>', $card);
        $this->assertStringNotContainsString('Withdraw permission to quote', $card);
    }

    public function test_the_pictures_card_adds_a_picture_once_in_place_removes_one_and_draws_a_sixth_disabled(): void
    {
        $this->signInAsMember();
        $this->scriptPage(R::answered(['pictures' => [R::picture('firstPicture')]]));
        $card = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowSessionReview::PICTURES);
        $this->assertStringContainsString(e(SessionReviewPictureWords::grant('Sample organization')), $card);
        $this->assertMatchesRegularExpression('#href="'.preg_quote(url(self::PAGE.'/'.R::REVIEW.'/pictures/new'), '#').'" data-mh-modal(="")? data-mh-target="sessionReviewPictures" data-testid="addSessionReviewPicture"#', $card, 'Add picture opens its form in the modal.');
        $form = (string) $this->get(self::PAGE.'/'.R::REVIEW.'/pictures/new')->assertOk()->getContent();
        $this->assertStringContainsString('data-mh-picture-reencode', $form, 'Every picture is drawn again before it is sent, so none leaves with its metadata.');
        $this->assertStringContainsString('data-mh-camera="class-review-picture"', $form, 'The form offers Take a picture.');
        $this->assertStringContainsString('src="/photos/sessionReviewPictures/'.A::id('firstPicture').'"', $card);
        $key = str_repeat('ab', 16);
        $bytes = "\x89PNG\r\n\x1a\nsample";
        $this->api->respond('POST', '/api/v1/sessionReviews/'.R::REVIEW.'/pictures', 201, R::picture('secondPicture'));

        $this->call('POST', self::PAGE.'/'.R::REVIEW.'/pictures', ['idempotencyKey' => $key], [], ['picture' => UploadedFile::fake()->createWithContent('class.png', $bytes)], InPlace::fromModal(url(self::PAGE)))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, url(self::PAGE));
        $this->api->respond('DELETE', '/api/v1/sessionReviews/'.R::REVIEW.'/pictures/'.A::id('firstPicture'), 204, null);
        $this->call('DELETE', self::PAGE.'/'.R::REVIEW.'/pictures/'.A::id('firstPicture'), [], [], [], InPlace::pressed(ShowSessionReview::PICTURES, url(self::PAGE)))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, url(self::PAGE));

        $sent = $this->api->callsTo('POST', '/api/v1/sessionReviews/'.R::REVIEW.'/pictures');
        $this->assertCount(1, $sent);
        $this->assertSame([$bytes, $key], [$sent[0]['body'], $sent[0]['headers']['Idempotency-Key'] ?? null]);
        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/sessionReviews/'.R::REVIEW.'/pictures/'.A::id('firstPicture')));
        $this->drawAfresh();
        $this->signInAsMember();
        $this->scriptPage(R::answered(['pictures' => array_map(static fn (int $place): array => R::picture('picture'.$place), [1, 2, 3, 4, 5])]));
        $full = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowSessionReview::PICTURES);
        $this->assertStringContainsString(SessionReviewPictureWords::AT_MOST, $full);
        $this->assertStringNotContainsString('/pictures/new', $full, 'A sixth is drawn disabled, with why.');
        $this->assertSame(5, substr_count($full, 'data-testid="sessionReviewPicture"'));
    }

    public function test_a_picture_refused_comes_back_to_its_form_in_the_servers_words(): void
    {
        $this->signInAsMember();
        $this->api->respond('POST', '/api/v1/sessionReviews/'.R::REVIEW.'/pictures', 422, A::refusal('reviewPictureLimitReached', 'A review takes five pictures at most. Remove one before adding another.'));
        $form = url(self::PAGE.'/'.R::REVIEW.'/pictures/new');

        $this->call('POST', self::PAGE.'/'.R::REVIEW.'/pictures', ['idempotencyKey' => str_repeat('cd', 16)], [], ['picture' => UploadedFile::fake()->createWithContent('a.png', "\x89PNG\r\n\x1a\nsixth")], InPlace::fromModal(url(self::PAGE)))
            ->assertRedirect($form);

        $this->get($form)->assertOk()->assertSeeText('A review takes five pictures at most. Remove one before adding another.');
    }

    /**
     * Script what the review's page reads: the registration, then its review.
     *
     * @param  array<string, mixed>  $review  The review.
     */
    private function scriptPage(array $review): void
    {
        $this->api->respond('GET', '/api/v1/registrations/'.self::REGISTRATION, 200, self::registration(self::REGISTRATION, 'Laser basics', R::onRegistration($review['state'], $review['quotable'])));
        $this->api->respond('GET', '/api/v1/sessionReviews/'.R::REVIEW, 200, $review);
    }

    /**
     * A past registration its person attended, as the server answers it to them.
     *
     * @param  string  $id  Its id.
     * @param  string  $title  Its class's title.
     * @param  ?array<string, mixed>  $sessionReview  The review it names.
     * @return array<string, mixed>
     */
    private static function registration(string $id, string $title, ?array $sessionReview): array
    {
        return [
            'id' => $id,
            'etag' => '"rb4c5d6e7f8091021324354657687980a"', 'session' => ['id' => A::id('reviewedClass'), 'etag' => '"r08de66634352dafc00057568ddf4910e"', 'name' => $title],
            'person' => A::personSummary('signedIn', 'Sample Member'), 'registeredBy' => null, 'registeredByIntegrationKey' => null,
            'state' => 'confirmed', 'priceFor' => 'member', 'price' => ['amount' => 0, 'currency' => 'USD'], 'invoiceId' => null, 'withoutCharge' => false,
            'reason' => null, 'createdAt' => A::MOMENT, 'confirmedAt' => A::MOMENT, 'canceledAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'cancelReason' => null, 'fullRefundUntil' => null, 'mayCancel' => false, 'sessionStartsAt' => '2030-01-15T09:30:00Z', 'mayCancelUntil' => '2030-01-15T09:30:00Z', 'mayChangePricingLevel' => false, 'mayMessage' => false, 'mayMessageUntil' => null, 'messageCount' => 0, 'pricingLevelChangeUntil' => null, 'materialsFeeKeptFrom' => null, 'guestCount' => 0, 'restsOn' => [], 'linked' => [],
            'noShow' => null, 'sessionReview' => $sessionReview, 'passIssuedAt' => null, 'checkedInAt' => A::MOMENT, 'attendance' => 'attended', 'completedAt' => null, 'notCompletedAt' => null,
        ];
    }
}
