<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Public\MembersOnly;
use App\Http\Controllers\Public\Sessions\JoinSide;
use App\Services\Api\BrowserHandle;
use App\Services\SignIn\SessionSignInStore;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;

/**
 * A document for members opened by a visitor (docs/design.md POR-18, CNT-2), with the client faked: the
 * page that offers joining and the sign-in that comes back to the address opened, with nothing of the
 * document read, for a document that exists and an id that names nothing alike; a browser the silent
 * finish signs in, and a person signed in, go on to the document as before; a form sent while signed out
 * is sent to sign in as before. A read of the document nobody scripted fails the test.
 */
final class MembersOnlyDocumentsTest extends PortalTestCase
{
    /** The handle the browser holds. */
    private const string HANDLE = 'aBrowserHandleOfFortyLettersAndDigits123';

    public function test_a_visitor_opening_a_document_sees_both_sides_and_nothing_of_the_document(): void
    {
        $this->scriptPlans();
        $path = '/portal/documents/'.A::id('page');

        $page = $this->get($path);

        $page->assertOk()->assertSee('<title>'.MembersOnly::TITLE.' · Sample organization</title>', false);
        $page->assertSeeInOrder([MembersOnly::TITLE, 'This is for members of Sample organization.',
            'data-testid="membersOnlyRegisterNonmember"', JoinSide::TITLE, 'Sample monthly plan', '$50.00 a month', 'href="/join"', JoinSide::BUTTON,
            'data-testid="membersOnlyRegisterMember"', 'I am a member', 'Email address', 'Password', 'Sign in'], false);
        $this->assertStringContainsString('name="returnTo" value="'.$path.'"', (string) $page->getContent(), 'The sign-in comes back to the document.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/documents/'.A::id('page')));
    }

    public function test_the_sign_in_link_comes_back_to_the_address_opened(): void
    {
        $this->scriptPlans();

        $page = $this->get('/portal/documents/'.A::id('page').'/files/'.A::id('rulesFile'));

        $page->assertOk()->assertSee('href="/sign-in/link-request?returnTo=%2Fportal%2Fdocuments%2F'.A::id('page').'%2Ffiles%2F'.A::id('rulesFile').'"', false);
    }

    public function test_an_id_that_names_nothing_draws_the_same_page(): void
    {
        $this->scriptPlans();
        $draw = fn (string $id): string => str_replace($id, 'theId', (string) strstr((string) $this->get('/portal/documents/'.$id)->assertOk()->getContent(), 'data-testid="devBar"', true));

        $this->assertSame($draw(A::id('page')), $draw(A::id('nothing')), 'The page, but for the development bar\'s list of calls, which differs from one request to the next.');
    }

    public function test_a_browser_the_silent_finish_signs_in_is_sent_on_to_the_document(): void
    {
        Http::fake(['https://api.mh.test/oauth/token' => Http::response(['token_type' => 'Bearer', 'expires_in' => 600, 'access_token' => 'personToken', 'refresh_token' => 'renewalValue'])]);
        $this->api->respond('POST', '/api/v1/frontendSignIns/codes', 200, ['code' => 'theCode', 'secondFactorSetUpDue' => false]);

        $this->withCookie(BrowserHandle::COOKIE, self::HANDLE)->get('/portal/documents')->assertStatus(303)->assertHeader('Location', '/portal/documents');

        $this->assertSame('personToken', $this->app->make(SessionSignInStore::class)->grant()?->accessToken);
    }

    public function test_a_person_signed_in_is_let_through_to_the_documents(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/documents', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId.'/registrations', 200, A::list([]));

        $this->get('/portal/documents')->assertOk()->assertSeeText('Nothing has been shared with you yet.')->assertDontSee('membersOnlyRegister');
    }

    public function test_a_form_sent_while_signed_out_is_still_sent_to_sign_in(): void
    {
        Route::middleware(['web', 'signedIn:forMembers'])->post('/aMembersForm', static fn (): string => 'done');

        $this->post('/aMembersForm', [], ['Referer' => 'http://localhost/aPage'])->assertHeader('Location', '/sign-in?returnTo=%2FaPage');
    }

    /**
     * Script listPlans: one plan joined online.
     */
    private function scriptPlans(): void
    {
        $this->api->respond('GET', '/api/v1/plans', 200, A::list([['id' => A::id('monthlyPlan'), 'etag' => '"r6eeb25c3f36ecd62a13a9627e5a3bc1a"', 'name' => 'Sample monthly plan', 'price' => C::money(5000), 'term' => 'monthly',
            'peopleCovered' => 1, 'gracePeriodSeconds' => 864000, 'firstTermStartsAfterProgram' => null, 'needsApproval' => false, 'publicCanBuy' => true, 'description' => null, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT, 'areas' => [], 'hours' => []]]));
    }
}
