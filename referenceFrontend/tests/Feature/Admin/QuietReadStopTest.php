<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Http\Middleware\RequireSignIn;
use App\Http\Middleware\StartBrowserSession;
use App\Services\Admin\Reauthentications;
use App\Services\Api\BrowserHandle;
use App\Services\Api\HttpApiTransport;
use App\Services\SignIn\SessionSignInStore;
use App\Support\QuietReadStop;
use App\Support\SignIn\TokenGrant;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * A part of a page reading itself again while it waits for one thing to settle (the header
 * MH-Read-Again, public/assets/parts.js) is no person's use of the sign-in (docs/design.md SEC-21). The
 * quiet read is any signed-in page's, whatever part it names, so it is sent here to the Hardware page,
 * whose calls are few, through the whole frontend and its real transport, the API scripted from the contract: each of its calls is marked so, its token
 * is sent as it is held and never renewed, and a read that can no longer read starts nothing (no
 * renewal, no second factor's dialog, no silent finish of a sign-in) and is answered as stopped, with no
 * later call of the request sent. The token address is not scripted, so any renewal fails the test.
 * Without the header the page is as every page.
 */
final class QuietReadStopTest extends SystemScreenTestCase
{
    /** A signed-in page, read as a wait's read is sent. */
    private const string PAGE = '/admin/hardware';

    /** The header a part's read is sent with. */
    private const array QUIET = [StartBrowserSession::QUIET_READ_HEADER => 'hardwareList'];

    /** @var list<string> What each call of a test's own page was answered, a refusal by its code. */
    private array $codes = [];

    public function test_on_a_quiet_read_every_call_is_marked_and_the_part_is_drawn(): void
    {
        $this->hardwareShown();

        $quiet = $this->get(self::PAGE, self::QUIET)->assertOk();

        $this->assertStringContainsString('id="hardwareList"', (string) $quiet->getContent());
        $this->assertNotEmpty(Http::recorded());
        foreach (Http::recorded() as [$sent]) {
            $this->assertSame(['1'], $sent->header(HttpApiTransport::READ_AGAIN_HEADER), $sent->url());
        }
    }

    public function test_without_the_header_no_call_is_marked(): void
    {
        $this->hardwareShown();

        $this->get(self::PAGE)->assertOk();

        $this->assertNotEmpty(Http::recorded());
        foreach (Http::recorded() as [$sent]) {
            $this->assertSame([], $sent->header(HttpApiTransport::READ_AGAIN_HEADER), $sent->url());
        }
    }

    public function test_a_token_due_for_renewal_is_sent_as_held_on_a_quiet_read_and_the_token_address_is_not_called(): void
    {
        $this->hardwareShown();
        $this->holding(new TokenGrant('heldToken', 'heldRenewal', time() + 600, time() - 1));

        $this->get(self::PAGE, self::QUIET)->assertOk();

        foreach (Http::recorded() as [$sent]) {
            $this->assertSame(['Bearer heldToken'], $sent->header('Authorization'), $sent->url());
        }
        $this->assertSame('heldRenewal', $this->grant()?->refreshToken);
    }

    public function test_a_token_that_ran_out_sends_nothing_and_answers_the_stop_with_the_grant_unchanged(): void
    {
        $this->hardwareShown();
        $this->holding(new TokenGrant('endedToken', 'keptRenewal', time() - 1));

        $read = $this->get(self::PAGE, self::QUIET);

        self::assertStopped($read);
        Http::assertNothingSent();
        $this->assertSame(['endedToken', 'keptRenewal'], [$this->grant()?->accessToken, $this->grant()?->refreshToken]);
    }

    public function test_no_credential_on_a_quiet_read_renews_nothing_signs_nobody_out_and_sends_no_later_call(): void
    {
        $this->signInHolding(PermissionKey::AccessHardwareView);
        $this->refuse('GET', '/api/v1/hardware', 401, 'noCredential', 'Sign in again.');

        $read = $this->get(self::PAGE, self::QUIET);

        self::assertStopped($read);
        $last = Http::recorded()->last();
        $this->assertSame('/api/v1/hardware', parse_url((string) ($last[0] ?? null)?->url(), PHP_URL_PATH), 'After the stop no call is sent.');
        $this->assertSame('theRefreshToken', $this->grant()?->refreshToken);
    }

    public function test_after_the_stop_no_later_call_of_the_request_is_sent_and_each_is_answered_unavailable(): void
    {
        $this->signInHolding();
        $this->refuse('GET', '/api/v1/tokens/current', 401, 'noCredential', 'Sign in again.');
        Route::middleware(['web', RequireSignIn::ALIAS])->get('/readsThreeTimes', function (): string {
            $api = $this->app->make(ApiClient::class);
            $codes = [];
            foreach ([1, 2, 3] as $read) {
                $answer = $api->readCurrentToken();
                $codes[] = $answer instanceof Refusal ? $answer->error->code : 'read';
            }
            $this->codes = $codes;

            return 'Read.';
        });

        self::assertStopped($this->get('/readsThreeTimes', self::QUIET));

        $this->assertSame(['read', 'noCredential', 'unavailable'], $this->codes);
        $this->assertCount(2, $this->sent('GET', '/api/v1/tokens/current'));
    }

    public function test_second_factor_needed_on_a_quiet_read_stops_it_with_no_dialog_begun_and_nothing_kept(): void
    {
        $this->signInHolding(PermissionKey::AccessHardwareView);
        $this->refuse('GET', '/api/v1/hardware', 403, 'secondFactorNeeded', 'Verify with your second factor.');

        $read = $this->get(self::PAGE, self::QUIET);

        self::assertStopped($read);
        $this->assertSame([], $this->sent('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps'));
        $this->assertSame([], $this->sent('POST', '/api/v1/frontendReauthentications'));
        $this->assertNull(session(Reauthentications::SESSION_KEY));
        $this->assertNull(session(Reauthentications::DIALOG_KEY));
        $this->assertSame('theRefreshToken', $this->grant()?->refreshToken);
    }

    public function test_a_quiet_read_with_nobody_signed_in_stops_without_a_silent_finish(): void
    {
        $read = $this->withCookie(BrowserHandle::COOKIE, 'aBrowserHandleOfFortyLettersAndDigits123')->get(self::PAGE, self::QUIET);

        self::assertStopped($read);
        Http::assertNothingSent();
        $this->assertNull(session('signIn.returnTo'));
    }

    /**
     * Sign in a person who may see hardware, and script the page's list with nothing in it.
     */
    private function hardwareShown(): void
    {
        $this->signInHolding(PermissionKey::AccessHardwareView);
        $this->answer('GET', '/api/v1/hardware', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->answer('GET', '/api/v1/hardwareReleases', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
    }

    /**
     * Hold a token of the test's own in the browser's session in place of the one signed in with.
     *
     * @param  TokenGrant  $grant  The token.
     */
    private function holding(TokenGrant $grant): void
    {
        $this->withSession([SessionSignInStore::GRANT => $grant->toArray()]);
    }

    /**
     * The token the browser's session holds after the request.
     */
    private function grant(): ?TokenGrant
    {
        return $this->app->make(SessionSignInStore::class)->grant();
    }

    /**
     * Assert that a read was answered as stopped: no content, the header that says so, not to be stored.
     *
     * @param  TestResponse<Response>  $read  The answer.
     */
    private static function assertStopped(TestResponse $read): void
    {
        $read->assertNoContent()->assertHeader(QuietReadStop::HEADER, '1');
        self::assertStringContainsString('no-store', (string) $read->headers->get('Cache-Control'));
    }
}
