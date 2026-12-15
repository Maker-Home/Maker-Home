<?php

declare(strict_types=1);

namespace Tests\Feature\Links;

use App\Http\Controllers\Public\Reviews\ShowSessionReviewLinkNotWorking;
use App\Services\Links\LinkTokens;
use App\Support\Portal\SessionReviewForm;
use App\Support\Portal\SessionReviewPictureWords;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\UploadedFile;
use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\SessionReviewAnswers as R;

/**
 * The pages the link in the notice that asks for a session review opens (docs/design.md EVT-47, SEC-32), with
 * the client faked: the landing exchanges the secret and goes on to an address with none; the page says the
 * review is confidential and asks each question by its type, none chosen, and the fixed question; Send
 * review sends only what was answered with the link's token and the review's tag, and the page then says it
 * was sent; a refusal is drawn beside the question it names with what was typed, and one that says it was
 * answered already is drawn alone; a link that no longer stands leads to the page that says so; and the card
 * Pictures from the class adds and removes with the link's token while the review is unsent, each thumbnail read
 * with that token.
 */
final class SessionReviewLinkTest extends PortalTestCase
{
    private const string LINK_SECRET = 'aSessionReviewLinkSecretOfAtLeastOneHundredTwentyEightBitsLong';

    private const string LINK_TOKEN = 'theSessionReviewLinksOwnTokenGivenOnce';

    /** The review at the API. */
    private const string API_REVIEW = '/api/v1/sessionReviews/'.R::REVIEW;

    /** The page. */
    private const string PAGE = '/sessionReviews/'.R::REVIEW;

    public function test_the_landing_exchanges_the_secret_and_goes_on_to_an_address_without_it(): void
    {
        $this->api->respond('POST', '/api/v1/linkSessions', 201, ['token' => self::LINK_TOKEN, 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 900), 'type' => 'sessionReview', 'recordId' => R::REVIEW]);

        $this->get('/sessionReviews/open?secret='.self::LINK_SECRET)->assertStatus(303)->assertRedirect(self::PAGE)->assertHeader('Referrer-Policy', 'no-referrer');

        $session = (string) json_encode($this->app->make(Session::class)->all());
        $this->assertStringContainsString(self::LINK_TOKEN, $session);
        $this->assertStringNotContainsString(self::LINK_SECRET, $session, 'The secret is kept nowhere.');
    }

    public function test_the_page_says_the_review_is_confidential_and_asks_each_question_by_its_type_with_none_chosen(): void
    {
        $this->holdToken();
        $this->api->respond('GET', self::API_REVIEW, 200, R::review());

        $page = $this->get(self::PAGE)->assertOk()->assertHeader('Cache-Control', 'no-store, private');

        $page->assertSeeText('Review: Laser basics')->assertSeeText(SessionReviewForm::confidential('Sample organization'));
        $page->assertSeeInOrder(['Overall, how was the class?', '>Poor<', '>Fair<', '>Good<', '>Very good<', '>Excellent<',
            'Would you recommend this class to a friend?', '>Yes<', '>No<', 'What would you change, or what stood out?', 'maxlength="2000"',
            e(SessionReviewForm::QUOTE_QUESTION), '>Send review</button>'], false);
        $page->assertDontSee(' checked', false)->assertSee('name="etag" value="'.e(R::TAG).'"', false);
        $page->assertSee('name="answers[overall]" value="1"', false)->assertSee('name="questions[comments]" value="text"', false);
        $page->assertDontSee('Sample Reviewer');
    }

    public function test_send_review_sends_only_what_was_answered_with_the_tag_and_the_page_then_says_it_was_sent(): void
    {
        $this->holdToken();
        $this->api->respond('POST', self::API_REVIEW.'/submit', 200, R::answered());

        $this->post(self::PAGE, ['etag' => R::TAG, 'questions' => ['overall' => 'scale', 'recommend' => 'yesNo', 'comments' => 'text'], 'answers' => ['overall' => '4', 'comments' => "More time\r\non the cutter."], 'quotable' => 'yes'])
            ->assertRedirect(self::PAGE);

        $sent = $this->api->callsTo('POST', self::API_REVIEW.'/submit')[0];
        $this->assertSame(['answers' => [['key' => 'overall', 'rating' => 4], ['key' => 'comments', 'words' => "More time\non the cutter."]], 'quotable' => true], $sent['body']);
        $this->assertSame(R::TAG, $sent['headers']['If-Match'] ?? null);
        $this->assertNull(session(LinkTokens::SESSION.'.sessionReview '.R::REVIEW), 'The link\'s token is forgotten once the review is sent.');
        $this->get(self::PAGE)->assertOk()->assertSeeText(SessionReviewForm::SENT_WORDS)->assertDontSee('Send review');
    }

    public function test_a_refusal_is_drawn_beside_the_question_it_names_with_what_was_typed(): void
    {
        $this->holdToken();
        $this->api->respond('POST', self::API_REVIEW.'/submit', 400, A::refusal('invalidArgument', 'Some of what was entered needs another look.', ['answers.1.words' => 'Write 2,000 characters at most.']));

        $this->post(self::PAGE, ['etag' => R::TAG, 'questions' => ['overall' => 'scale', 'comments' => 'text'], 'answers' => ['overall' => '5', 'comments' => 'Too long.']])->assertRedirect(self::PAGE);

        $this->api->respond('GET', self::API_REVIEW, 200, R::review());
        $page = $this->get(self::PAGE)->assertOk();
        $page->assertSeeText('Some of what was entered needs another look.')->assertSeeInOrder(['>Too long.</textarea>', 'Write 2,000 characters at most.'], false);
        $page->assertSee('name="answers[overall]" value="5" checked', false);
        $this->assertNotNull(session(LinkTokens::SESSION.'.sessionReview '.R::REVIEW), 'The link\'s token is kept after a refusal that does not end it.');
    }

    public function test_a_review_answered_already_is_said_alone_in_the_servers_words(): void
    {
        $this->holdToken();
        $this->api->respond('POST', self::API_REVIEW.'/submit', 409, A::refusal('alreadyAnswered', 'This review was sent already.'));

        $this->post(self::PAGE, ['etag' => R::TAG, 'questions' => ['overall' => 'scale'], 'answers' => ['overall' => '3']])->assertRedirect(self::PAGE);

        $this->get(self::PAGE)->assertOk()->assertSee('data-testid="sessionReviewLinkEnded">This review was sent already.</p>', false)->assertDontSee('Send review');
        $this->assertSame([], $this->api->callsTo('GET', self::API_REVIEW), 'Nothing is read once the review has ended.');
    }

    public function test_a_link_that_no_longer_stands_leads_to_the_page_that_says_so_with_a_way_to_sign_in(): void
    {
        $this->holdToken();
        $this->api->respond('GET', self::API_REVIEW, 401, A::refusal('noCredential', 'Sign in first.'));

        $this->get(self::PAGE)->assertRedirect('/sessionReviews/notWorking');
        $this->get('/sessionReviews/notWorking')->assertOk()->assertSeeText(ShowSessionReviewLinkNotWorking::WORDS)
            ->assertSee('href="http://localhost/signIn?returnTo=%2Fportal%2Fregistrations"', false);
        $this->assertNull(session(LinkTokens::SESSION.'.sessionReview '.R::REVIEW));
    }

    public function test_the_pictures_card_adds_and_removes_with_the_links_token_and_reads_each_thumbnail_with_it(): void
    {
        $this->holdToken();
        $this->api->respond('GET', self::API_REVIEW, 200, R::review(['pictures' => [R::picture('linkPicture')]]));
        $picture = A::id('linkPicture');

        $page = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertStringContainsString(e(SessionReviewPictureWords::grant('Sample organization')), $page);
        $this->assertStringContainsString('src="/sessionReviews/'.R::REVIEW.'/pictures/'.$picture.'"', $page, 'Its reader holds no person\'s credentials, so the thumbnail is read with the link\'s token.');
        $this->api->respondWithFile('GET', '/api/v1/sessionReviewPictures/'.$picture, "\x89PNG\r\n\x1a\n".str_repeat("\0", 16), 'image/png', 'picture.png');
        $thumbnail = $this->get(self::PAGE.'/pictures/'.$picture)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/sessionReviewPictures/'.$picture), 'Read with the link\'s token, which the page holds.');
        $this->assertStringStartsWith("\x89PNG", (string) $thumbnail->getContent());
        $this->api->respond('POST', self::API_REVIEW.'/pictures', 201, R::picture('addedPicture'));
        $this->call('POST', self::PAGE.'/pictures', ['idempotencyKey' => str_repeat('ef', 16)], [], ['picture' => UploadedFile::fake()->createWithContent('class.jpg', "\xFF\xD8\xFFsample")])->assertRedirect(self::PAGE);
        $this->api->respond('DELETE', self::API_REVIEW.'/pictures/'.$picture, 204, null);
        $this->call('DELETE', self::PAGE.'/pictures/'.$picture)->assertRedirect(self::PAGE);

        $this->assertCount(1, $this->api->callsTo('POST', self::API_REVIEW.'/pictures'));
        $this->assertCount(1, $this->api->callsTo('DELETE', self::API_REVIEW.'/pictures/'.$picture));
        $this->api->respond('POST', self::API_REVIEW.'/submit', 200, R::answered());
        $this->post(self::PAGE, ['etag' => R::TAG, 'questions' => ['overall' => 'scale'], 'answers' => ['overall' => '4']])->assertRedirect(self::PAGE);
        $this->get(self::PAGE)->assertOk()->assertDontSee(SessionReviewPictureWords::TITLE);
    }

    /**
     * Keep the link's token in this browser's session, as the landing does.
     */
    private function holdToken(): void
    {
        $this->withSession([LinkTokens::SESSION => ['sessionReview '.R::REVIEW => ['token' => self::LINK_TOKEN, 'type' => 'sessionReview', 'recordId' => R::REVIEW, 'expiresAt' => time() + 900]]]);
    }
}
