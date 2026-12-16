<?php

declare(strict_types=1);

namespace Tests\Feature\SignInLinks;

use App\ApiClient\ApiTransport;
use App\Http\Middleware\ContentSecurityHeaders;
use App\Services\Api\BrowserHandle;
use App\Services\SignIn\LinkPages;
use App\Support\Ids;
use App\Support\SignIn\OpenedLink;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\MemoryLogger;
use Tests\Support\ScriptedApi;
use Tests\TestCase;

/**
 * The pages of an emailed link, through the frontend's whole layer with the API scripted as the contract
 * answers (docs/design.md API-13, SEC-14, SEC-16, SEC-20, SEC-32, MEM-21, D199): the landing that opens every
 * type of link and goes on at once to its page, the press, the password a set-up or reset link sets, the press
 * of a link that confirms a new sign-in address, undoes a change of it or confirms an address for messages
 * with what each page says once it is done, the request for a reset link or a sign-in link with the one
 * sentence its page says after it, and the page that says a link does not work, drawn where the link or its
 * form stands. Each page sends what was typed and shows what the server answered, and decides nothing, but
 * that a form drawn for another link than the one open now is sent nowhere, and that the landing draws no page
 * and opens nothing for what a browser does not navigate to.
 */
final class LinkPagesTest extends TestCase
{
    /** A link's secret, as it arrives in the landing's query. */
    private const string SECRET = 'aLinksSecretOfTheShapeTheServerSends0123';

    /** A typed password. */
    private const string PASSWORD = 'a typed password of some length';

    /** The handle an answer gives. */
    private const string HANDLE = 'aBrowserHandleOfFortyLettersAndDigits123';

    /** The operations' paths. */
    private const string OPEN = '/api/v1/frontendSignIns/openedLinks';

    private const string PRESS = '/api/v1/frontendSignIns/linkPresses';

    private const string NEW_PASSWORD = '/api/v1/frontendSignIns/newPasswords';

    private const string LINK_REQUEST = '/api/v1/frontendSignIns/linkRequests';

    private const string CONFIRM_ADDRESS = '/api/v1/frontendSignIns/signInAddressConfirmations';

    private const string UNDO_ADDRESS = '/api/v1/frontendSignIns/signInAddressUndos';

    private const string CONFIRM_MESSAGE_ADDRESS = '/api/v1/frontendSignIns/messageAddressConfirmations';

    /** The API, scripted. */
    private ScriptedApi $api;

    public function test_a_sign_in_link_is_opened_with_its_secret_in_the_body_and_the_browser_goes_on_at_once_to_an_address_without_it(): void
    {
        $this->api->respond('POST', self::OPEN, 200, self::opened('signIn'));

        $landing = $this->get('/sign-in/link?secret='.self::SECRET);

        $landing->assertStatus(303)->assertHeader('Location', '/sign-in/link');
        $landing->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', (string) $landing->headers->get('Cache-Control'));
        $call = $this->api->callsTo('POST', self::OPEN)[0];
        $this->assertSame(['secret' => self::SECRET], $call['body']);
        $this->assertSame([], $call['query']);
        $this->assertArrayHasKey(ApiTransport::FIRST_PARTY, $call['headers']);
        $this->assertArrayHasKey(ApiTransport::KEY_ONLY, $call['headers']);
    }

    public function test_the_press_page_says_whose_sign_in_it_is_and_whose_it_replaces(): void
    {
        $this->api->respond('POST', self::OPEN, 200, self::opened('signIn', ['replaces' => 'Another Person']));
        $this->get('/sign-in/link?secret='.self::SECRET);

        $page = $this->get('/sign-in/link');

        $page->assertOk();
        $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));
        $page->assertSee('data-testid="linkFor"', false)->assertSee('This link signs in Sample Member, member@example.org.');
        $page->assertSee('data-testid="linkReplaces"', false)->assertSee('This browser is signed in as Another Person.');
        $page->assertSee('action="/sign-in/link"', false)->assertSee('>Sign in</button>', false);
        $page->assertSee('name="openingId" value="'.$this->openingId().'"', false);
        $this->assertSame(1, count($this->api->callsBesideTheOrganization()), 'Drawing the page asks nothing and presses nothing.');
    }

    public function test_the_press_page_says_nothing_of_a_replaced_sign_in_where_the_browser_has_none(): void
    {
        $this->api->respond('POST', self::OPEN, 200, self::opened('signIn', ['signInAddress' => null]));
        $this->get('/sign-in/link?secret='.self::SECRET);

        $page = $this->get('/sign-in/link');

        $page->assertOk()->assertSee('This link signs in Sample Member.')->assertDontSee('data-testid="linkReplaces"', false);
    }

    public function test_a_reset_link_goes_on_to_the_new_password_or_to_the_second_factor_first_as_the_server_answers(): void
    {
        $this->api->respond('POST', self::OPEN, 200, self::opened('passwordReset'));
        $this->get('/sign-in/link?secret='.self::SECRET)->assertRedirect('/sign-in/new-password');

        $this->api->respond('POST', self::OPEN, 200, self::opened('passwordReset', ['secondFactorFirst' => true]));
        $this->get('/sign-in/link?secret='.self::SECRET)->assertRedirect('/sign-in/second-factor?step=link');
    }

    public function test_a_landing_a_browser_does_not_navigate_to_opens_nothing(): void
    {
        foreach (['image', 'script', 'iframe', 'empty'] as $destination) {
            $this->get('/sign-in/link?secret='.self::SECRET, ['Sec-Fetch-Dest' => $destination])->assertStatus(303)->assertHeader('Location', '/sign-in/link');
        }

        $this->assertSame([], $this->api->calls, 'A picture another site points at a link spends nothing of the server\'s.');
        $this->api->respond('POST', self::OPEN, 200, self::opened('signIn'));
        $this->get('/sign-in/link?secret='.self::SECRET, ['Sec-Fetch-Dest' => 'document'])->assertHeader('Location', '/sign-in/link');
        $this->assertCount(1, $this->api->callsTo('POST', self::OPEN));
    }

    public function test_a_landing_with_an_empty_secret_asks_nothing_and_its_own_page_says_the_link_does_not_work(): void
    {
        $this->get('/sign-in/link?secret=')->assertStatus(303)->assertRedirect('/sign-in/link');
        $this->get('/sign-in/link')->assertOk()->assertSee('data-testid="linkNotWorking"', false);

        $this->assertSame([], $this->api->callsBesideTheOrganization());
    }

    public function test_a_link_the_server_says_does_not_work_is_said_so_at_the_landings_own_address(): void
    {
        $this->api->respond('POST', self::OPEN, 422, A::refusal('linkNotWorking', 'This link does not work.'));

        $this->get('/sign-in/link?secret='.self::SECRET)->assertRedirect('/sign-in/link');
        $page = $this->get('/sign-in/link');

        $page->assertOk()->assertSee('data-testid="linkNotWorking"', false)->assertDontSee('data-testid="linkRefusal"', false);
        $page->assertSee('href="/sign-in/reset"', false);
        $this->assertNull($this->app['session.store']->get(LinkPages::OPENED));
    }

    public function test_a_link_the_server_cannot_open_now_shows_its_words_in_place_of_the_sentence(): void
    {
        $this->api->respond('POST', self::OPEN, 429, A::refusal('overLimit', 'Too many tries. Wait a minute and open the link again.'));

        $this->get('/sign-in/link?secret='.self::SECRET)->assertRedirect('/sign-in/link');
        $page = $this->get('/sign-in/link');

        $page->assertOk()->assertSee('data-testid="linkRefusal"', false)->assertSee('Too many tries. Wait a minute and open the link again.');
        $page->assertDontSee('data-testid="linkNotWorking"', false)->assertDontSee('A developer');
    }

    public function test_the_press_page_with_no_sign_in_link_opened_says_the_link_does_not_work(): void
    {
        $this->get('/sign-in/link')->assertOk()->assertSee('data-testid="linkNotWorking"', false)->assertDontSee('data-testid="linkFor"', false);

        $this->api->respond('POST', self::OPEN, 200, self::opened('passwordReset'));
        $this->get('/sign-in/link?secret='.self::SECRET);
        $this->get('/sign-in/link')->assertOk()->assertSee('data-testid="linkNotWorking"', false);
    }

    public function test_a_landing_refused_after_a_sign_in_link_was_opened_says_the_link_does_not_work_in_the_servers_words(): void
    {
        $this->open('signIn');
        $this->api->respond('POST', self::OPEN, 429, A::refusal('overLimit', 'Too many tries. Wait a minute and open the link again.'));

        $this->get('/sign-in/link?secret='.self::SECRET)->assertRedirect('/sign-in/link');
        $page = $this->get('/sign-in/link');

        $page->assertOk()->assertSee('data-testid="linkRefusal"', false)->assertSee('Too many tries. Wait a minute and open the link again.');
        $page->assertDontSee('data-testid="linkFor"', false);
    }

    public function test_a_press_that_signs_in_goes_to_the_finish_keeps_the_new_handle_and_forgets_the_link(): void
    {
        $opening = $this->open('signIn');
        $this->api->respondWithHeaders('POST', self::PRESS, 200, ['state' => 'signedIn'], ['MH-Browser-Session' => self::HANDLE]);

        $pressed = $this->post('/sign-in/link', [OpenedLink::FIELD => $opening]);

        $pressed->assertStatus(303)->assertRedirect('/sign-in/finish');
        $call = $this->api->callsTo('POST', self::PRESS)[0];
        $this->assertSame(['openingId' => $opening], $call['body'], 'The press names the opening the server gave, as the form carried it.');
        $this->assertArrayHasKey(ApiTransport::FIRST_PARTY, $call['headers']);
        $cookie = $pressed->getCookie(BrowserHandle::COOKIE);
        $this->assertInstanceOf(Cookie::class, $cookie);
        $this->assertSame(self::HANDLE, $cookie->getValue());
        $this->assertNull($this->app['session.store']->get(LinkPages::OPENED));
    }

    public function test_a_press_with_a_second_factor_to_give_goes_to_its_step_for_the_link(): void
    {
        $opening = $this->open('signIn');
        $this->api->respond('POST', self::PRESS, 200, ['state' => 'secondFactorNeeded']);

        $this->post('/sign-in/link', [OpenedLink::FIELD => $opening])->assertStatus(303)->assertRedirect('/sign-in/second-factor?step=link');
    }

    public function test_a_press_of_a_link_that_does_not_work_leads_to_the_page_that_says_so(): void
    {
        $opening = $this->open('signIn');
        $this->api->respond('POST', self::PRESS, 422, A::refusal('linkNotWorking', 'This link does not work.'));

        $this->post('/sign-in/link', [OpenedLink::FIELD => $opening])->assertRedirect('/sign-in/link');
        $this->get('/sign-in/link')->assertOk()->assertSee('data-testid="linkNotWorking"', false)->assertDontSee('data-testid="linkFor"', false);
    }

    public function test_a_press_the_server_cannot_answer_now_comes_back_to_the_press_page_in_its_words(): void
    {
        $opening = $this->open('signIn');
        $this->api->respond('POST', self::PRESS, 503, A::refusal('unavailable', 'The member system cannot answer just now. Try again in a minute.'));

        $this->post('/sign-in/link', [OpenedLink::FIELD => $opening])->assertRedirect('/sign-in/link');
        $page = $this->get('/sign-in/link');

        $page->assertOk()->assertSee('data-testid="linkRefusal"', false)->assertSee('The member system cannot answer just now. Try again in a minute.');
        $page->assertSee('data-testid="linkFor"', false);
    }

    public function test_a_press_of_a_page_drawn_for_one_link_after_another_landed_presses_nothing_and_names_the_link_open_now(): void
    {
        $first = $this->open('signIn', ['name' => 'Member A', 'signInAddress' => 'a@example.org']);
        $this->get('/sign-in/link')->assertSee('This link signs in Member A, a@example.org.');
        $second = $this->open('signIn', ['name' => 'Member B', 'signInAddress' => 'b@example.org']);

        $pressed = $this->post('/sign-in/link', [OpenedLink::FIELD => $first]);
        $page = $this->get('/sign-in/link');

        $this->assertNotSame($first, $second, 'Each opening has an id of its own.');
        $pressed->assertStatus(303)->assertHeader('Location', '/sign-in/link');
        $this->assertSame([], $this->api->callsTo('POST', self::PRESS), 'The press of the page that said A signs nobody in.');
        $page->assertOk()->assertSee('data-testid="anotherOpening"', false)->assertSee('This link signs in Member B, b@example.org.');
        $page->assertSee('name="openingId" value="'.$second.'"', false)->assertDontSee('Member A');
        $this->post('/sign-in/link')->assertHeader('Location', '/sign-in/link');
        $this->assertSame([], $this->api->callsTo('POST', self::PRESS), 'A press that names no opening presses nothing.');
    }

    public function test_a_press_the_server_says_names_another_opening_than_it_holds_changes_nothing_and_comes_back_in_its_words(): void
    {
        $opening = $this->open('signIn', ['name' => 'Member A']);
        $this->api->respond('POST', self::PRESS, 409, A::refusal('anotherLinkOpened', 'Another emailed link was opened in this browser since this page was shown, so nothing was done.'));

        $pressed = $this->post('/sign-in/link', [OpenedLink::FIELD => $opening]);
        $page = $this->get('/sign-in/link');

        $this->assertSame(['openingId' => $opening], $this->api->callsTo('POST', self::PRESS)[0]['body'], 'The form\'s opening is the one the server is asked about.');
        $pressed->assertStatus(303)->assertHeader('Location', '/sign-in/link');
        $this->assertNull($pressed->getCookie(BrowserHandle::COOKIE), 'Nothing signs the browser in.');
        $page->assertOk()->assertSee('data-testid="linkRefusal"', false)->assertSee('Another emailed link was opened in this browser since this page was shown, so nothing was done.');
    }

    public function test_a_new_password_from_a_page_drawn_for_one_link_after_another_landed_sets_nothing_and_names_the_link_open_now(): void
    {
        $reset = $this->open('passwordReset', ['name' => 'Member A']);
        $this->open('signIn', ['name' => 'Member B']);

        $set = $this->post('/sign-in/new-password', ['password' => self::PASSWORD, OpenedLink::FIELD => $reset]);

        $set->assertStatus(303)->assertHeader('Location', '/sign-in/link');
        $this->assertSame([], $this->api->callsTo('POST', self::NEW_PASSWORD), 'No password is set for B from the page that said A.');
        $this->get('/sign-in/link')->assertSee('data-testid="anotherOpening"', false)->assertSee('This link signs in Member B');
        $this->assertSame([], $this->app['session.store']->getOldInput(), 'The password typed is put back nowhere.');
    }

    public function test_a_form_of_a_link_with_none_open_any_more_says_the_link_does_not_work_and_sends_nothing(): void
    {
        $this->post('/sign-in/link', [OpenedLink::FIELD => '0123456789abcdef0123456789abcdef'])->assertHeader('Location', '/sign-in/link');
        $this->post('/sign-in/new-password', ['password' => self::PASSWORD, OpenedLink::FIELD => '0123456789abcdef0123456789abcdef'])->assertHeader('Location', '/sign-in/link');
        $this->get('/sign-in/link')->assertOk()->assertSee('data-testid="linkNotWorking"', false);

        $this->assertSame([], $this->api->callsBesideTheOrganization());
    }

    public function test_the_new_password_page_says_the_lengths_the_server_answered_and_draws_the_field_empty(): void
    {
        $this->api->respond('POST', self::OPEN, 200, self::opened('passwordReset'));
        $this->get('/sign-in/link?secret='.self::SECRET);

        $page = $this->get('/sign-in/new-password');

        $page->assertOk();
        $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));
        $page->assertSee('data-testid="newPasswordForm"', false)->assertSee('action="/sign-in/new-password"', false);
        $page->assertSee('Use at least 15 characters. 20 or more is better.');
        $page->assertSee('<label class="form-label required" for="newPassword">New password</label>', false);
        $page->assertSee('name="password" value=""', false)->assertSee('minlength="15"', false);
        $page->assertSee('>Set password</button>', false)->assertSee('name="openingId" value="'.$this->openingId().'"', false);
    }

    public function test_the_new_password_page_with_no_link_kept_still_asks_and_leaves_the_judging_to_the_server(): void
    {
        $page = $this->get('/sign-in/new-password');

        $page->assertOk()->assertSee('data-testid="newPasswordForm"', false)->assertDontSee('minlength', false)->assertDontSee('Use at least');
        $page->assertDontSee('name="openingId"', false);
    }

    public function test_a_password_set_from_the_link_is_sent_once_in_the_body_and_signs_in(): void
    {
        $opening = $this->open('passwordReset');
        $this->api->respondWithHeaders('POST', self::NEW_PASSWORD, 200, ['state' => 'signedIn'], ['MH-Browser-Session' => self::HANDLE]);

        $set = $this->post('/sign-in/new-password', ['password' => self::PASSWORD, OpenedLink::FIELD => $opening]);

        $set->assertStatus(303)->assertRedirect('/sign-in/finish');
        $this->assertSame(['password' => self::PASSWORD, 'openingId' => $opening], $this->api->callsTo('POST', self::NEW_PASSWORD)[0]['body']);
        $cookie = $set->getCookie(BrowserHandle::COOKIE);
        $this->assertInstanceOf(Cookie::class, $cookie);
        $this->assertSame(self::HANDLE, $cookie->getValue());
    }

    public function test_a_password_set_with_the_second_factor_still_to_give_goes_to_its_step(): void
    {
        $opening = $this->open('passwordReset');
        $this->api->respond('POST', self::NEW_PASSWORD, 200, ['state' => 'secondFactorNeeded']);

        $this->post('/sign-in/new-password', ['password' => self::PASSWORD, OpenedLink::FIELD => $opening])->assertRedirect('/sign-in/second-factor?step=link');
    }

    public function test_a_password_the_account_does_not_take_comes_back_beside_the_field_with_the_field_empty(): void
    {
        $opening = $this->open('passwordReset');
        $this->api->respond('POST', self::NEW_PASSWORD, 400, A::refusal('invalidArgument', 'The password is not one the account takes.', ['password' => 'Use at least 15 characters.']));

        $this->post('/sign-in/new-password', ['password' => self::PASSWORD, OpenedLink::FIELD => $opening])->assertStatus(303)->assertRedirect('/sign-in/new-password');
        $page = $this->get('/sign-in/new-password');

        $page->assertSee('data-testid="linkRefusal"', false)->assertSee('id="newPassword-error">Use at least 15 characters.</div>', false);
        $page->assertSee('name="password" value=""', false)->assertSee('aria-invalid="true"', false);
        $this->assertStringNotContainsString(self::PASSWORD, (string) $page->getContent());
    }

    public function test_a_password_set_from_a_link_that_does_not_work_comes_back_to_its_page_which_says_so(): void
    {
        $opening = $this->open('passwordReset');
        $this->api->respond('POST', self::NEW_PASSWORD, 422, A::refusal('linkNotWorking', 'This link does not work.'));

        $this->post('/sign-in/new-password', ['password' => self::PASSWORD, OpenedLink::FIELD => $opening])->assertRedirect('/sign-in/new-password');
        $this->get('/sign-in/new-password')->assertOk()->assertSee('data-testid="linkNotWorking"', false)->assertDontSee('data-testid="newPasswordForm"', false);
        $this->get('/sign-in/new-password')->assertOk()->assertSee('data-testid="newPasswordForm"', false);
    }

    public function test_a_set_up_link_goes_on_to_choose_a_password_headed_for_a_first_one(): void
    {
        $this->api->respond('POST', self::OPEN, 200, self::opened('setUp'));
        $this->get('/sign-in/link?secret='.self::SECRET)->assertRedirect('/sign-in/new-password');

        $page = $this->get('/sign-in/new-password');

        $page->assertOk()->assertSee('<h1 class="page-title">Choose your password</h1>', false)->assertSee('Use at least 15 characters.');
        $page->assertSee('name="openingId" value="'.$this->openingId().'"', false);
        $this->api->respond('POST', self::OPEN, 200, self::opened('setUp', ['secondFactorFirst' => true]));
        $this->get('/sign-in/link?secret='.self::SECRET)->assertRedirect('/sign-in/second-factor?step=link');
    }

    /**
     * Each link that signs nobody in: its type, its page, the words its page says, its press's call, the
     * view its page draws once it is done and what it says then.
     *
     * @return array<string, array{0: string, 1: string, 2: list<string>, 3: string, 4: string, 5: string}>
     */
    public static function actingLinks(): array
    {
        return [
            'a new sign-in address' => ['signInAddress', '/sign-in/confirm-address', ['Press the button to sign in with <strong>new@example.org</strong> from now on.', '>Confirm this address</button>'], self::CONFIRM_ADDRESS, 'addressConfirmed', 'The address is confirmed. A notification is sent to the address it replaces.'],
            'the undo' => ['undoSignInAddress', '/sign-in/undo-address', ['Press the button to make this address your sign-in address again. Every device signed in to the account is signed out, and the address that replaced it no longer signs in.', '>Put this address back</button>'], self::UNDO_ADDRESS, 'addressUndone', 'This address is your sign-in address again, and every device that was signed in is signed out.'],
            'an address for messages' => ['messageAddress', '/sign-in/confirm-message-address', ['Someone gave <strong>typed@example.org</strong> as the address for notifications about a member\'s record.', 'If you press the button, those notifications will be sent to this address. If you do not know why you were asked, close this page: nothing is sent here until it is confirmed.', '>Send notifications to this address</button>'], self::CONFIRM_MESSAGE_ADDRESS, 'messageAddressConfirmed', 'Thank you. The address is confirmed, and notifications go to it as they should.'],
        ];
    }

    /**
     * @param  string  $type  The link's type.
     * @param  string  $page  Its page.
     * @param  list<string>  $words  What its page says.
     * @param  string  $operation  Its press's call.
     * @param  string  $done  The test id of what its page says once it is done.
     * @param  string  $doneWords  What its page says then.
     */
    #[DataProvider('actingLinks')]
    public function test_a_link_that_signs_nobody_in_goes_on_to_its_page_whose_press_sends_the_opening_and_comes_back_to_say_it_is_done(string $type, string $page, array $words, string $operation, string $done, string $doneWords): void
    {
        $this->api->respond('POST', self::OPEN, 200, self::opened($type));
        $this->get('/sign-in/link?secret='.self::SECRET)->assertStatus(303)->assertRedirect($page);
        $opening = $this->openingId();

        $drawn = $this->get($page);

        $drawn->assertOk()->assertSee('action="'.$page.'"', false)->assertSee('name="openingId" value="'.$opening.'"', false)->assertDontSee('Sample Member');
        $this->assertStringContainsString('no-store', (string) $drawn->headers->get('Cache-Control'));
        foreach ($words as $said) {
            $drawn->assertSee($said, false);
        }
        $this->assertCount(0, $this->api->callsTo('POST', $operation), 'Drawing the page presses nothing.');
        $this->api->respond('POST', $operation, 204);

        $pressed = $this->post($page, [OpenedLink::FIELD => $opening]);

        $pressed->assertStatus(303)->assertRedirect($page);
        $this->assertSame(['openingId' => $opening], $this->api->callsTo('POST', $operation)[0]['body'], 'The press names the opening alone.');
        $this->assertNull($this->app['session.store']->get(LinkPages::OPENED), 'The link is forgotten once used.');
        $this->assertNull($pressed->getCookie(BrowserHandle::COOKIE), 'Nothing signs the browser in.');
        $this->get($page)->assertOk()->assertSee('data-testid="'.$done.'"', false)->assertSee($doneWords)->assertDontSee('name="openingId"', false);
        $this->get($page)->assertOk()->assertSee('data-testid="linkNotWorking"', false)->assertDontSee($doneWords);
    }

    public function test_the_page_of_a_new_sign_in_address_says_messages_move_only_where_the_server_said_so(): void
    {
        $this->open('signInAddress', ['messagesMove' => true]);
        $this->get('/sign-in/confirm-address')->assertSee('from now on. We will send your messages there too.', false);

        $this->open('signInAddress');
        $this->get('/sign-in/confirm-address')->assertDontSee('We will send your messages there too.');
    }

    public function test_the_undo_page_once_the_address_is_back_offers_a_new_password(): void
    {
        $opening = $this->open('undoSignInAddress');
        $this->api->respond('POST', self::UNDO_ADDRESS, 204);
        $this->post('/sign-in/undo-address', [OpenedLink::FIELD => $opening]);

        $this->get('/sign-in/undo-address')->assertOk()->assertSee('href="/sign-in/reset"', false)->assertSee('Choose a new password now.');
    }

    public function test_a_press_of_an_undo_drawn_after_another_link_landed_sends_nothing_and_draws_the_link_open_now(): void
    {
        $undo = $this->open('undoSignInAddress');
        $this->open('messageAddress');

        $pressed = $this->post('/sign-in/undo-address', [OpenedLink::FIELD => $undo]);

        $pressed->assertStatus(303)->assertHeader('Location', '/sign-in/confirm-message-address');
        $this->assertSame([], $this->api->callsTo('POST', self::UNDO_ADDRESS), 'The undo the page showed is not pressed.');
        $this->get('/sign-in/confirm-message-address')->assertSee('data-testid="anotherOpening"', false)->assertSee('typed@example.org');
    }

    public function test_a_press_of_a_link_that_signs_nobody_in_that_does_not_work_comes_back_to_its_page_which_says_so(): void
    {
        $opening = $this->open('messageAddress');
        $this->api->respond('POST', self::CONFIRM_MESSAGE_ADDRESS, 422, A::refusal('linkNotWorking', 'This link does not work.'));

        $this->post('/sign-in/confirm-message-address', [OpenedLink::FIELD => $opening])->assertRedirect('/sign-in/confirm-message-address');
        $this->assertNull($this->app['session.store']->get(LinkPages::OPENED));
        $this->get('/sign-in/confirm-message-address')->assertOk()->assertSee('data-testid="linkNotWorking"', false)->assertDontSee('typed@example.org');
    }

    public function test_the_page_of_a_link_that_signs_nobody_in_with_none_of_its_type_open_says_the_link_does_not_work(): void
    {
        $this->open('signIn');

        foreach (['/sign-in/confirm-address', '/sign-in/undo-address', '/sign-in/confirm-message-address'] as $page) {
            $this->get($page)->assertOk()->assertSee('data-testid="linkNotWorking"', false)->assertDontSee('name="openingId"', false);
        }
    }

    public function test_the_reset_page_asks_for_the_address_and_a_request_is_answered_with_the_one_sentence(): void
    {
        $page = $this->get('/sign-in/reset');
        $page->assertOk()->assertSee('data-testid="resetForm"', false)->assertSee('action="/sign-in/reset"', false);
        $page->assertSee('<label class="form-label required" for="resetAddress">Email address</label>', false)->assertSee('>Send me a reset link</button>', false);
        $page->assertDontSee('type="email"', false);
        $this->api->respond('POST', self::LINK_REQUEST, 202);

        $asked = $this->post('/sign-in/reset', ['address' => 'member@example.org']);

        $asked->assertStatus(303)->assertRedirect('/sign-in/reset');
        $this->assertSame(['address' => 'member@example.org', 'type' => 'passwordReset'], $this->api->callsTo('POST', self::LINK_REQUEST)[0]['body']);
        $this->get('/sign-in/reset')->assertOk()->assertSee('data-testid="link-sent"', false)
            ->assertSee('If that address can sign in here, a link is on its way to it.')->assertDontSee('member@example.org')->assertDontSee('data-testid="resetForm"', false);
        $this->get('/sign-in/reset')->assertOk()->assertSee('data-testid="resetForm"', false)->assertDontSee('data-testid="link-sent"', false);
    }

    public function test_a_refused_reset_request_comes_back_in_the_servers_words_with_only_the_address_put_back(): void
    {
        $this->api->respond('POST', self::LINK_REQUEST, 429, A::refusal('overLimit', 'Too many links asked for. Try again in 40 minutes.'));

        $this->post('/sign-in/reset', ['address' => 'member@example.org'])->assertStatus(303)->assertRedirect('/sign-in/reset');
        $page = $this->get('/sign-in/reset');

        $page->assertSee('Too many links asked for. Try again in 40 minutes.')->assertSee('value="member@example.org"', false);
    }

    public function test_the_link_request_page_asks_for_a_sign_in_link_and_a_refusal_goes_back_to_it(): void
    {
        $this->get('/sign-in/link-request')->assertOk()->assertSeeInOrder(['Email me a sign-in link', 'Email address', 'Send me a sign-in link', 'Back to sign in'])
            ->assertSee('action="/sign-in/link-request"', false);
        $this->api->respond('POST', self::LINK_REQUEST, 202);
        $this->post('/sign-in/link-request', ['address' => 'admin'])->assertStatus(303)->assertRedirect('/sign-in/link-request');
        $this->assertSame(['address' => 'admin', 'type' => 'signIn'], $this->api->callsTo('POST', self::LINK_REQUEST)[0]['body']);
        $this->get('/sign-in/link-request')->assertOk()->assertSee('data-testid="link-sent"', false)
            ->assertSee('If that address can sign in here, a link is on its way to it.')->assertDontSee('data-testid="linkRequestForm"', false);

        $this->api->respond('POST', self::LINK_REQUEST, 429, A::refusal('overLimit', 'Too many links asked for. Try again in 40 minutes.'));
        $this->post('/sign-in/link-request', ['address' => 'member@example.org'])->assertRedirect('/sign-in/link-request');

        $session = $this->app['session.store'];
        $this->assertSame(['address' => 'member@example.org'], $session->getOldInput());
        $this->assertSame('signInLink', $session->get('admin.refusal')['form'] ?? null);
        $this->assertSame('overLimit', $session->get('admin.refusal')['code'] ?? null);

        $form = $this->get('/sign-in/link-request');

        $form->assertOk()->assertSee('data-testid="signInLinkError"', false)->assertSee('data-code="overLimit"', false);
        $form->assertSeeInOrder(['Email me a sign-in link', 'Too many links asked for. Try again in 40 minutes.', 'id="linkUrl" name="address" value="member@example.org"'], false);
    }

    public function test_the_link_request_page_says_the_same_whether_or_not_the_address_is_on_file(): void
    {
        $this->api->respond('POST', self::LINK_REQUEST, 202);
        $this->api->respond('POST', self::LINK_REQUEST, 202);

        $this->post('/sign-in/link-request', ['address' => 'member@example.org'])->assertStatus(303)->assertRedirect('/sign-in/link-request');
        $onFile = $this->get('/sign-in/link-request')->assertOk();
        $this->post('/sign-in/link-request', ['address' => 'nobody@example.org'])->assertStatus(303)->assertRedirect('/sign-in/link-request');
        $notOnFile = $this->get('/sign-in/link-request')->assertOk();

        $onFile->assertSee('data-testid="link-sent"', false)->assertDontSee('member@example.org');
        $notOnFile->assertDontSee('nobody@example.org');
        $this->assertSame(self::withoutPerRequestValues($onFile), self::withoutPerRequestValues($notOnFile), 'The page draws nothing of the address, so it is the same either way (SEC-16).');
    }

    public function test_a_key_that_may_not_sign_people_in_is_said_so_on_the_page(): void
    {
        $this->api->respond('POST', self::LINK_REQUEST, 403, A::refusal('permissionMissing', 'This site may not do that.', [], 'system.signIn.pass'));

        $asked = $this->post('/sign-in/reset', ['address' => 'member@example.org']);

        $asked->assertStatus(503)->assertSee('data-refusal="keyMayNotSignIn"', false)->assertSee('data-testid="keyMayNotSignIn"', false);
        $this->assertNull($this->app['session.store']->get('admin.refusal'), 'Nothing is kept for the next page.');
    }

    /**
     * Each press of a link's pages, with the call it makes.
     *
     * @return array<string, array{0: string, 1: string, 2: array<string, string>, 3: string}>
     */
    public static function presses(): array
    {
        return [
            'the landing' => ['GET', '/sign-in/link?secret='.self::SECRET, [], self::OPEN],
            'the press' => ['POST', '/sign-in/link', [], self::PRESS],
            'the new password' => ['POST', '/sign-in/new-password', ['password' => self::PASSWORD], self::NEW_PASSWORD],
            'the sign-in form\'s link' => ['POST', '/sign-in/link-request', ['address' => 'member@example.org'], self::LINK_REQUEST],
            'the new address' => ['POST', '/sign-in/confirm-address', [], self::CONFIRM_ADDRESS],
            'the undo' => ['POST', '/sign-in/undo-address', [], self::UNDO_ADDRESS],
            'the address for messages' => ['POST', '/sign-in/confirm-message-address', [], self::CONFIRM_MESSAGE_ADDRESS],
        ];
    }

    /**
     * @param  string  $method  The press's method.
     * @param  string  $path  Where it is sent.
     * @param  array<string, string>  $fields  What it sends.
     * @param  string  $operation  The call it makes.
     */
    #[DataProvider('presses')]
    public function test_a_key_that_may_not_sign_people_in_is_the_sign_in_forms_own_page_on_every_page_of_a_link(string $method, string $path, array $fields, string $operation): void
    {
        $opening = match ($operation) {
            self::PRESS => [OpenedLink::FIELD => $this->open('signIn')],
            self::NEW_PASSWORD => [OpenedLink::FIELD => $this->open('passwordReset')],
            self::CONFIRM_ADDRESS => [OpenedLink::FIELD => $this->open('signInAddress')],
            self::UNDO_ADDRESS => [OpenedLink::FIELD => $this->open('undoSignInAddress')],
            self::CONFIRM_MESSAGE_ADDRESS => [OpenedLink::FIELD => $this->open('messageAddress')],
            default => [],
        };
        $this->api->respond('POST', $operation, 403, A::refusal('permissionMissing', 'This site may not do that.', [], 'system.signIn.pass'));

        $response = $method === 'GET' ? $this->followingRedirects()->get($path) : $this->post($path, [...$fields, ...$opening]);

        $response->assertStatus(503)->assertSee('data-testid="signInRefused"', false)->assertSee('data-testid="keyMayNotSignIn"', false);
        $response->assertDontSee('This site may not do that.');
    }

    /**
     * Every page of a link, as a browser can open it, with the referrer it sends: none from the landing's
     * own address, which a link's secret reaches.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function pages(): array
    {
        return [
            'the press page' => ['/sign-in/link', 'no-referrer'],
            'the new password' => ['/sign-in/new-password', 'same-origin'],
            'the reset' => ['/sign-in/reset', 'same-origin'],
            'the link request' => ['/sign-in/link-request', 'same-origin'],
            'the new address, which with no such link open says the link does not work' => ['/sign-in/confirm-address', 'same-origin'],
            'the undo, the same' => ['/sign-in/undo-address', 'same-origin'],
            'the address for messages, the same' => ['/sign-in/confirm-message-address', 'same-origin'],
        ];
    }

    /**
     * @param  string  $path  The page.
     * @param  string  $referrer  The referrer policy it carries.
     */
    #[DataProvider('pages')]
    public function test_every_page_of_a_link_carries_the_policy_and_nothing_inline_and_needs_nobody_signed_in(string $path, string $referrer): void
    {
        $this->api->respond('POST', self::OPEN, 200, self::opened('signIn'));
        $this->get('/sign-in/link?secret='.self::SECRET);

        $page = $this->get($path);

        $page->assertOk()->assertHeader('Content-Security-Policy', ContentSecurityHeaders::POLICY)->assertHeader('Referrer-Policy', $referrer);
        self::assertNothingInline($page);
    }

    /**
     * A page's body with the values each request draws afresh left out: the forgery token and the nonce.
     *
     * @param  TestResponse<Response>  $page  The page.
     */
    private static function withoutPerRequestValues(TestResponse $page): string
    {
        return (string) preg_replace(['/(name="_token" value=|name="csrf-token" content=|nonce=)"[^"]*"/'], '$1""', (string) $page->getContent());
    }

    /**
     * The page has no inline script, no style attribute and no style element.
     *
     * @param  TestResponse<Response>  $page  The page.
     */
    private static function assertNothingInline(TestResponse $page): void
    {
        $html = (string) $page->getContent();
        self::assertDoesNotMatchRegularExpression('/<script(?![^>]*\ssrc=)[^>]*>/i', $html, 'No inline script.');
        self::assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $html, 'No style attribute.');
        self::assertDoesNotMatchRegularExpression('/<style\b/i', $html, 'No style element.');
    }

    /**
     * Open a link in this browser, as its landing does, the server answering it as given.
     *
     * @param  string  $type  What a press of it does.
     * @param  array<string, mixed>  $fields  Fields of the answer in place of the defaults.
     * @return string The id of the opening, which its page's form carries.
     */
    private function open(string $type, array $fields = []): string
    {
        $this->api->respond('POST', self::OPEN, 200, self::opened($type, $fields));
        $this->get('/sign-in/link?secret='.self::SECRET)->assertStatus(303);

        return $this->openingId();
    }

    /**
     * The id of the opening of the link open in this browser.
     */
    private function openingId(): string
    {
        $kept = $this->app['session.store']->get(LinkPages::OPENED);
        $this->assertIsArray($kept);
        $this->assertIsString($kept['openingId'] ?? null);

        return $kept['openingId'];
    }

    /**
     * An opened link as the API answers it.
     *
     * @param  string  $type  What a press of it does.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function opened(string $type, array $fields = []): array
    {
        $setsPassword = in_array($type, ['passwordReset', 'setUp'], true);
        $namesNobody = in_array($type, ['undoSignInAddress', 'messageAddress'], true);

        return [
            'type' => $type,
            'name' => $namesNobody ? null : 'Sample Member',
            'signInAddress' => $namesNobody || $type === 'signInAddress' ? null : 'member@example.org',
            'replaces' => null,
            'minPasswordLength' => $setsPassword ? 15 : null,
            'suggestedPasswordLength' => $setsPassword ? 20 : null,
            'secondFactorFirst' => false,
            'address' => match ($type) {
                'signInAddress' => 'new@example.org',
                'messageAddress' => 'typed@example.org',
                default => null,
            },
            'messagesMove' => false,
            'openingId' => '0O'.bin2hex(random_bytes((Ids::LENGTH - 2) / 2)),
            ...$fields,
        ];
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api = (new ScriptedApi)->always('GET', '/api/v1/organization', 200, A::organization());
        $this->app->instance(ApiTransport::class, $this->api);
        $this->app->instance(LoggerInterface::class, new MemoryLogger);
    }
}
