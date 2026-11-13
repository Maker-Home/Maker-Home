<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The public home page for a visitor and for a signed-in person: the way in for the first, and for the
 * second that they are signed in, their portal and the way out, with no call to the API made to say so.
 */
final class PublicHomeTest extends TestCase
{
    public function test_a_visitor_is_offered_sign_in_and_the_page_may_be_kept(): void
    {
        Http::fake();

        $response = $this->get('/');

        $response->assertOk();
        $response->assertSee('href="http://localhost/signIn?returnTo=%2Fportal"', false);
        $response->assertSee('>Sign in</a>', false);
        $response->assertDontSee('data-testid="signedIn"', false);
        $response->assertDontSee('Sign out');
        $response->assertDontSee('action="http://localhost/signOut"', false);
        $this->assertStringNotContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        Http::assertNothingSent();
    }

    public function test_a_signed_in_person_is_shown_signed_in_with_their_portal_and_sign_out_and_no_sign_in(): void
    {
        Http::fake();
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);

        $response = $this->get('/');

        $response->assertOk();
        $response->assertSee('data-testid="signedIn"', false);
        $response->assertSee('Signed in');
        $response->assertSee('href="http://localhost/portal"', false);
        $response->assertSee('Your portal');
        $response->assertSee('action="http://localhost/signOut"', false);
        $response->assertSee('name="_token"', false);
        $response->assertSee('Sign out');
        $response->assertDontSee('/signIn?returnTo', false);
        $response->assertDontSee('>Sign in</a>', false);
        $response->assertHeader('Cache-Control', 'no-store, private');
        Http::assertNothingSent();
    }
}
