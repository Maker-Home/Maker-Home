<?php

declare(strict_types=1);

namespace Tests\Feature\PublicEvents;

use App\Http\Controllers\Public\Events\ShowEventPicture;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request as SentRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\TestCase;

/**
 * The two addresses of an event's picture (docs/design.md EVT-42). The first, which the server hands to
 * each place an event is posted, is read as nobody: whoever's browser asks, signed in as an admin or not,
 * the API is called with no person's token, so it gives exactly what a visitor is given, and the answer
 * starts no session and sets no cookie. The second, the admin's, is read by the admin's own session, so a
 * draft's picture is given there to a person the server says may see every event. Each passes a picture
 * on with the type the server read, as an attachment, the first kept a year by the browser alone and the
 * admin's not kept at all, as nothing served to a signed-in person is (SEC-62), and answers a
 * refusal, or a file of a type no page draws, not found with nothing in it and nothing kept. The
 * A third, the signed-in person's, reads `readEventPicture` by their own session, so the picture of an
 * event for members is given where the server gives it to them, and nowhere else; a browser with nobody
 * signed in is answered not found there and asks the API nothing. The
 * frontend's own transport is used whole, over a faked HTTP client, so the test reads the Authorization
 * header each call really sent. The server's "API" here gives the published event's picture to anyone,
 * the event for members' only to the signed-in person's token, and the draft's only to the
 * admin's token by the managed read.
 */
final class EventPictureAddressesTest extends TestCase
{
    private const string ADMIN_TOKEN = 'theSignedInAdminsOwnToken';

    private const string BYTES = "\x89PNG\r\n\x1a\nsample";

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(static function (SentRequest $sent): PromiseInterface {
            $path = (string) parse_url($sent->url(), PHP_URL_PATH);
            $picture = Http::response(self::BYTES, 200, ['Content-Type' => 'image/png', 'Content-Disposition' => 'attachment; filename="picture.png"']);
            $notFound = Http::response(A::refusal('notFound', 'There is no such picture.'), 404);

            return match (true) {
                $path === '/api/v1/events/'.A::id('fair').'/pictures/'.A::id('fairPic') => $picture,
                $path === '/api/v1/events/'.A::id('fair').'/pictures/'.A::id('pageText') => Http::response('<script>alert(1)</script>', 200, ['Content-Type' => 'text/html', 'Content-Disposition' => 'attachment; filename="page.html"']),
                $path === '/api/v1/events/'.A::id('club').'/pictures/'.A::id('clubPic') => $sent->hasHeader('Authorization', 'Bearer '.self::ADMIN_TOKEN) ? $picture : $notFound,
                $path === '/api/v1/managedEvents/'.A::id('draft').'/pictures/'.A::id('draftPic') => $sent->hasHeader('Authorization', 'Bearer '.self::ADMIN_TOKEN) ? $picture : $notFound,
                default => $notFound,
            };
        });
    }

    /**
     * Sign an admin in through the browser.
     */
    private function signInAsAdmin(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant(self::ADMIN_TOKEN, 'renewalValue', time() + 600))->toArray()]);
    }

    /**
     * Ask the first address for a picture.
     *
     * @param  string  $event  The event's id's word.
     * @param  string  $picture  The picture's id's word.
     * @return TestResponse<Response>
     */
    private function publicPicture(string $event, string $picture): TestResponse
    {
        return $this->get('/events/'.A::id($event).'/pictures/'.A::id($picture));
    }

    /**
     * Ask the admin's address for a picture.
     *
     * @param  string  $event  The event's id's word.
     * @param  string  $picture  The picture's id's word.
     * @return TestResponse<Response>
     */
    private function adminPicture(string $event, string $picture): TestResponse
    {
        return $this->get('/admin/events/'.A::id($event).'/pictures/'.A::id($picture));
    }

    /**
     * Hold a picture passed on, with its headers.
     *
     * @param  TestResponse<Response>  $answer  The answer.
     * @param  string  $kept  How it is kept: by the browser alone for a year at the first address, and
     *                        never at the admin's, since nothing served to a signed-in person is kept.
     */
    private function assertPicture(TestResponse $answer, string $kept = 'immutable, max-age=31536000, private'): void
    {
        $answer->assertOk();
        $this->assertSame(self::BYTES, $answer->getContent());
        $answer->assertHeader('Content-Type', 'image/png')->assertHeader('Cache-Control', $kept)->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith('attachment', (string) $answer->headers->get('Content-Disposition'));
    }

    /**
     * Hold an answer not found, with nothing in it and nothing kept.
     *
     * @param  TestResponse<Response>  $answer  The answer.
     */
    private function assertNothing(TestResponse $answer): void
    {
        $answer->assertNotFound()->assertHeader('Cache-Control', 'no-store, private')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame('', $answer->getContent());
    }

    public function test_the_first_address_is_the_path_the_server_hands_to_each_place(): void
    {
        // The server builds it as the event's page, `/events/` and its id, then `/pictures/` and the
        // picture's id (CalendarFeedFiles::EVENT_PAGE_PATH and EVENT_PICTURE_PATH on the server).
        $path = '/events/'.A::id('fair').'/pictures/'.A::id('fairPic');
        $this->assertSame($path, route('events.picture', ['eventId' => A::id('fair'), 'eventPictureId' => A::id('fairPic')], false));
        $this->assertSame($path, ShowEventPicture::path(A::id('fair'), A::id('fairPic')), 'The pages draw the picture from the same address.');
    }

    public function test_the_first_address_gives_a_visitor_and_a_signed_in_admin_the_same_picture_read_as_nobody(): void
    {
        $visitor = $this->publicPicture('fair', 'fairPic');
        $this->signInAsAdmin();
        $admin = $this->publicPicture('fair', 'fairPic');

        foreach ([$visitor, $admin] as $answer) {
            $this->assertPicture($answer);
            $this->assertSame([], $answer->headers->getCookies(), 'The answer starts no session and sets no cookie.');
        }
        Http::assertSentCount(2);
        Http::assertSent(static fn (SentRequest $sent): bool => str_ends_with($sent->url(), '/api/v1/events/'.A::id('fair').'/pictures/'.A::id('fairPic')));
        Http::assertNotSent(static fn (SentRequest $sent): bool => $sent->hasHeader('Authorization'));
    }

    public function test_the_first_address_gives_a_signed_in_admin_nothing_of_a_draft_a_private_event_an_old_id_or_an_id_that_names_nothing(): void
    {
        $this->signInAsAdmin();

        foreach ([['draft', 'draftPic'], ['private', 'privatePic'], ['fair', 'replacedPic'], ['nothing', 'nothingPic']] as [$event, $picture]) {
            $this->assertNothing($this->publicPicture($event, $picture));
        }
        $this->assertNothing($this->publicPicture('fair', 'pageText'));
        Http::assertSentCount(5);
        Http::assertNotSent(static fn (SentRequest $sent): bool => $sent->hasHeader('Authorization') || str_contains($sent->url(), '/managedEvents/'));
    }

    public function test_the_session_address_gives_a_members_event_picture_to_the_person_the_server_gives_it_and_nothing_to_anyone_else(): void
    {
        $signedOut = $this->get('/portal/events/'.A::id('club').'/pictures/'.A::id('clubPic'));
        $this->assertNothing($signedOut);
        Http::assertNothingSent();

        $this->signInAsAdmin();
        $this->assertPicture($this->get('/portal/events/'.A::id('club').'/pictures/'.A::id('clubPic')), 'immutable, max-age=31536000, private');
        $this->assertNothing($this->get('/portal/events/'.A::id('draft').'/pictures/'.A::id('draftPic')));
        $this->assertNothing($this->publicPicture('club', 'clubPic'));

        Http::assertSent(static fn (SentRequest $sent): bool => str_ends_with($sent->url(), '/api/v1/events/'.A::id('club').'/pictures/'.A::id('clubPic'))
            && $sent->hasHeader('Authorization', 'Bearer '.self::ADMIN_TOKEN));
        Http::assertSent(static fn (SentRequest $sent): bool => str_ends_with($sent->url(), '/api/v1/events/'.A::id('club').'/pictures/'.A::id('clubPic')) && ! $sent->hasHeader('Authorization'));
    }

    public function test_the_admins_address_gives_a_drafts_picture_by_the_admins_own_session(): void
    {
        $this->signInAsAdmin();

        $this->assertPicture($this->adminPicture('draft', 'draftPic'), 'no-store, private');

        Http::assertSent(static fn (SentRequest $sent): bool => str_ends_with($sent->url(), '/api/v1/managedEvents/'.A::id('draft').'/pictures/'.A::id('draftPic'))
            && $sent->hasHeader('Authorization', 'Bearer '.self::ADMIN_TOKEN));
    }

    public function test_the_admins_address_answers_a_refusal_not_found_and_asks_a_visitor_to_sign_in(): void
    {
        $this->get('/admin/events/'.A::id('draft').'/pictures/'.A::id('draftPic'))->assertRedirect();
        Http::assertNotSent(static fn (SentRequest $sent): bool => str_contains($sent->url(), '/managedEvents/'));

        $this->signInAsAdmin();
        $this->assertNothing($this->adminPicture('draft', 'replacedPic'));
    }
}
