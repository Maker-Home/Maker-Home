<?php

declare(strict_types=1);

namespace Tests\Feature\FirstParty;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\SignInPages\SignInPagesTestCase;
use Tests\Support\FirstParty\MarkedFrontends;

/**
 * A browser's session opened through a frontend's key is of no use at the server's pages or at the authorization
 * address (API-16, SEC-21).
 */
final class PagesRefuseAHandleTest extends SignInPagesTestCase
{
    public function test_a_signed_in_handle_sent_as_the_pages_cookie_is_not_signed_in_at_the_pages(): void
    {
        $frontends = $this->app->make(MarkedFrontends::class);
        $frontend = $frontends->make();
        $handle = $frontends->signedInHandle($frontend, $this->callers->signedIn()['session']);
        $payload = DB::table('laravel_sessions')->where('id', $handle)->value('payload');
        $this->cookie = $handle;

        $page = $this->browse('GET', '/signIn/security');

        $this->assertSame('/signIn', $this->pathOf($page), 'The pages send the browser to sign in.');
        $this->assertNotNull($this->cookie);
        $this->assertNotSame($handle, $this->cookie, 'The handle is never adopted as the pages\' session.');
        $this->assertSame($payload, DB::table('laravel_sessions')->where('id', $handle)->value('payload'), 'The handle\'s session is left as it was.');
    }

    public function test_a_signed_in_handle_sent_as_the_pages_cookie_gets_no_code_at_the_authorization_address(): void
    {
        $frontends = $this->app->make(MarkedFrontends::class);
        $frontend = $frontends->make();
        $signedIn = $this->callers->signedIn();
        $this->cookie = $frontends->signedInHandle($frontend, $signedIn['session']);
        $verifier = Str::random(64);

        $response = $this->browse('GET', '/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $signedIn['client']->public_id,
            'redirect_uri' => $signedIn['client']->redirect_uris[0],
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'state' => 'state-'.Str::random(16),
            'scope' => 'everything',
        ]));

        $this->assertSame('/signIn', $this->pathOf($response), 'The browser is sent to sign in, and is given no code.');
    }

    public function test_a_session_the_pages_gave_is_still_theirs(): void
    {
        $this->browserSignedIn();
        $before = $this->cookie;

        $this->browse('GET', '/signIn/security')->assertStatus(200);

        $this->assertSame($before, $this->cookie);
    }
}
