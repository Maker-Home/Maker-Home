<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Support\SignInPages\SignInPagesNotices;

/**
 * Secrets the sign-in pages keep out of where they do not belong (docs/design.md SEC-20, SEC-32, LOG-1,
 * LOG-3): the web server's log names the path and never the query string; a link's secret is never in the
 * browser's session, even when nothing is opened after it; and a password typed into a form that is
 * refused is never kept in the browser's session to show again.
 */
final class SecretsKeptOutTest extends SignInPagesTestCase
{
    public function test_the_web_server_logs_the_path_and_never_the_query_string_where_a_links_secret_travels(): void
    {
        $site = (string) file_get_contents(dirname(base_path()).'/dev/site.conf');

        $this->assertSame(1, preg_match('/^log_format makerHome \'([^\']*)\';$/m', $site, $format), 'The site has one log format.');
        $this->assertStringContainsString('"$request_method $uri"', $format[1] ?? '', 'The path alone is logged.');
        $this->assertDoesNotMatchRegularExpression('/\$(?:request(?![_a-z])|request_uri|args|query_string)/', $format[1] ?? '', 'Neither the query string nor the whole request line, which carries it, is logged.');
    }

    public function test_opening_a_link_keeps_its_secret_nowhere_in_the_browsers_session(): void
    {
        $person = $this->people->withSignIn();
        $this->browse('POST', '/signIn/link', ['address' => $this->addressOf($person)]);
        $this->workQueue();
        $path = $this->linkSentTo(SignInPagesNotices::SIGN_IN_LINK, $this->addressOf($person));
        $secret = self::secretOf($path);
        $this->cookie = null;

        $this->assertSame('/signIn/emailedLink', $this->pathOf($this->browse('GET', $path)));

        $this->assertNotSame([], $this->sessionValues(), 'The browser has a session, which keeps the link it opened.');
        $this->assertStringNotContainsString($secret, (string) json_encode($this->sessionValues()), 'No value of the session holds the secret.');
    }

    public function test_a_refused_form_keeps_no_password_typed_in_the_browsers_session(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->signInWithPassword($this->addressOf($person));
        $this->browse('GET', '/signIn/security')->assertStatus(200);

        $refused = $this->browse('POST', '/signIn/security/password', ['currentPassword' => self::PASSWORD, 'password' => 'one new password typed', 'passwordAgain' => 'another new password typed']);
        $this->assertSame(302, $refused->getStatusCode());
        $kept = (string) json_encode($this->sessionValues());
        $this->assertStringNotContainsString(self::PASSWORD, $kept);
        $this->assertStringNotContainsString('one new password typed', $kept);
        $this->assertStringNotContainsString('another new password typed', $kept);
        $this->follow($refused)->assertSee('The two passwords are not the same.');

        $this->cookie = null;
        $this->browse('POST', '/signIn/password', ['address' => 'not an address', 'password' => 'typed on the sign-in page', 'remember' => 'yes']);
        $kept = (string) json_encode($this->sessionValues());
        $this->assertStringNotContainsString('typed on the sign-in page', $kept);
        $this->assertStringContainsString('not an address', $kept, 'The address typed is shown again.');
    }
}
