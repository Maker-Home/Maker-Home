<?php

declare(strict_types=1);

namespace Tests\Feature\Production;

use Illuminate\Support\Str;
use Tests\Feature\SignInPages\SignInPagesTestCase;

/**
 * Through the tunnel the browser holds https addresses, though the connector reaches PHP over a socket
 * with no TLS (docs/design.md SEC-18, SEC-53, SEC-54): a request on the connector's listener that the
 * front states came over HTTPS is answered with https addresses, the authorization address's hand-off to
 * the sign-in page and a sign-in page's own redirect alike, and one the front states came over plain HTTP
 * is sent to the https address with nothing served or taken, so a password is never typed on a page loaded
 * over plain HTTP nor sent in clear more than once. A request on any other listener says itself whether it
 * is secure.
 */
final class ConnectorAddressesTest extends SignInPagesTestCase
{
    /** What the web server tells PHP on the connector's own listener, for a browser that reached the front over HTTPS. */
    private const array ON_CONNECTOR = ['MH_LISTENER' => 'connector', 'HTTP_X_FORWARDED_PROTO' => 'https'];

    /** The same, for a browser that reached the front over plain HTTP. */
    private const array PLAIN_ON_CONNECTOR = ['MH_LISTENER' => 'connector', 'HTTP_X_FORWARDED_PROTO' => 'http'];

    /** The server's host name as the web server hands it to PHP over a socket: plain HTTP. */
    private const string PLAIN = 'http://server.localhost';

    public function test_the_authorization_address_sends_a_browser_on_the_connector_to_the_sign_in_page_over_https(): void
    {
        $sent = $this->browse('GET', $this->authorizeAddress(), server: self::ON_CONNECTOR);

        $sent->assertStatus(302);
        $this->assertStringStartsWith('https://', (string) $sent->headers->get('Location'));
    }

    public function test_a_sign_in_form_sent_on_the_connector_sends_the_browser_back_to_the_authorization_address_over_https(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->browse('GET', $this->authorizeAddress(), server: self::ON_CONNECTOR)->assertStatus(302);
        $this->browse('GET', self::PLAIN.'/signIn', server: self::ON_CONNECTOR)->assertStatus(200);

        $signedIn = $this->browse('POST', self::PLAIN.'/signIn/password', ['address' => $this->addressOf($person), 'password' => self::PASSWORD], self::ON_CONNECTOR);

        $signedIn->assertStatus(303);
        $this->assertStringStartsWith('https://server.localhost/oauth/authorize?', (string) $signedIn->headers->get('Location'));
    }

    public function test_a_refused_sign_in_form_on_the_connector_sends_the_browser_back_over_https(): void
    {
        $this->browse('GET', self::PLAIN.'/signIn', server: self::ON_CONNECTOR)->assertStatus(200);

        $refused = $this->browse('POST', self::PLAIN.'/signIn/password', ['address' => 'nobody-'.Str::random(8).'@example.org', 'password' => 'not the password'], self::ON_CONNECTOR);

        $refused->assertStatus(303);
        $this->assertStringStartsWith('https://', (string) $refused->headers->get('Location'));
    }

    public function test_a_sign_in_page_asked_through_the_front_over_plain_http_is_sent_to_https_and_a_form_posted_so_signs_nobody_in(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);

        $page = $this->browse('GET', self::PLAIN.'/signIn?from=plain', server: self::PLAIN_ON_CONNECTOR);
        $posted = $this->browse('POST', self::PLAIN.'/signIn/password', ['address' => $this->addressOf($person), 'password' => self::PASSWORD], self::PLAIN_ON_CONNECTOR);

        $page->assertStatus(308);
        $this->assertSame('https://server.localhost/signIn?from=plain', $page->headers->get('Location'));
        $posted->assertStatus(308);
        $this->assertSame('https://server.localhost/signIn/password', $posted->headers->get('Location'));
        $this->assertSame([], $this->openSessionsOf($person), 'A form posted over plain HTTP signs nobody in.');
    }

    public function test_a_request_on_a_direct_listener_is_not_made_secure_by_anything_it_sends(): void
    {
        $this->browse('GET', self::PLAIN.'/signIn', server: ['MH_LISTENER' => 'direct'])->assertStatus(200);

        $refused = $this->browse('POST', self::PLAIN.'/signIn/password', ['address' => 'nobody-'.Str::random(8).'@example.org', 'password' => 'not the password'], ['MH_LISTENER' => 'direct', 'HTTP_X_FORWARDED_PROTO' => 'https']);

        $refused->assertStatus(303);
        $this->assertStringStartsWith('http://', (string) $refused->headers->get('Location'));
    }

    /**
     * An authorization request a client would send, for a browser that is not signed in, as the web
     * server hands it to PHP over a socket.
     */
    private function authorizeAddress(): string
    {
        $client = $this->callers->client();

        return self::PLAIN.'/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $client['client']->public_id,
            'redirect_uri' => $client['returnAddress'],
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', Str::random(64), true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'state' => 'state-'.Str::random(16),
            'scope' => 'everything',
        ]);
    }
}
