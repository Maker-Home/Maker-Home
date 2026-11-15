<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Http\Middleware\SignInPages\PageHeaders;
use Database\Fixtures\FrontendFixture;

/**
 * Where a form of the sign-in pages may post (docs/design.md SEC-18, R275): to the server itself and to
 * the origin of each registered client's return address, since a browser holds a form's post to the
 * policy through the redirects that follow it, and a sign-in ends by sending the browser back to its
 * client on another origin. Without the client's origin there, a browser blocks the return after the
 * password form.
 */
final class FormActionTest extends SignInPagesTestCase
{
    public function test_a_registered_clients_origin_is_where_the_pages_forms_may_post_and_no_other(): void
    {
        $port = random_int(20000, 60000);
        $this->app->make(FrontendFixture::class)->otherClient("http://client.localhost:{$port}/stage/clientReturns/formAction{$port}");

        foreach (['/signIn', '/signIn/reset'] as $page) {
            $this->cookie = null;
            $policy = (string) $this->browse('GET', $page)->headers->get(PageHeaders::POLICY_HEADER);

            $this->assertSame(1, preg_match('/(?:^|; )form-action ([^;]*)/', $policy, $formAction), $page);
            $origins = explode(' ', $formAction[1] ?? '');
            $this->assertSame("'self'", $origins[0], $page);
            $this->assertContains("http://client.localhost:{$port}", $origins, $page);
            $this->assertNotContains("http://nobody.localhost:{$port}", $origins, $page);
            $this->assertNotContains("http://client.localhost:{$port}/stage/clientReturns/formAction{$port}", $origins, 'An origin, never the whole address.');
        }
    }
}
