<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Middleware\ContentSecurityHeaders;
use App\Services\Portal\BadgeSignOut;
use App\Support\Portal\DeviceName;
use App\Support\Portal\PortalShell;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The member's badge on the phone (App\Http\Controllers\Portal\Badge; docs/design.md section 10.3, ACC-5,
 * ACC-26, ACC-28, POR-3, POR-4): the badge page is generic, opens no session, sets no cookie and holds
 * nothing of a person; the frontend's time is answered to anyone; enrolling calls enrollBadge for the
 * signed-in person alone, with the key, the browser's short name and a key for a repeat, passes the
 * forgery check by the browser's same-origin mark, and answers the cap as its code; whether a phone is
 * still enrolled is read from the person's own list; and the scripts make the key not extractable, draw
 * the code with DOM methods and forget the badge at sign-out.
 */
final class BadgeTest extends PortalTestCase
{
    /** A phone's public key as the badge's script sends it: 32 bytes in base64url with no padding. */
    private const string KEY = '7fx1GktXkGDv-ESES_BBZgOQYMWYmRAFZGBsULhpgcE';

    /** A phone's browser, as it names itself. */
    private const string PHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1';

    public function test_the_badge_page_is_generic_and_holds_nothing_of_the_person_signed_in(): void
    {
        $this->signInAsMember(['displayName' => 'Ada Sample'], [self::membershipAnswer('good')]);
        $this->app->make('session.store')->flash('badgeSample', 'kept for the next page');

        $response = $this->get('/portal/badge');

        self::assertGenericAnswer($response, 'text/html; charset=utf-8');
        $html = (string) $response->getContent();
        $response->assertDontSee('Ada Sample')->assertDontSee('member@example.org')->assertDontSee($this->personId);
        $this->assertStringNotContainsString('<form', $html, 'The page the worker keeps carries no form and so no forgery secret.');
        $this->assertStringNotContainsString('name="_token"', $html);
        $this->assertStringNotContainsString('data-field="standing"', $html, 'Nothing of membership or standing.');
        $this->assertStringNotContainsString('data-testid="accountMenu"', $html);
        $response->assertSeeInOrder(['data-testid="badgeClose"', 'data-testid="badgeCode"', 'data-testid="badgeTurn"', 'data-testid="badgeNotice"', '<h1 class="mh-badge__name" data-testid="badgeName">Your badge</h1>', 'Works with no signal. Hold it up to the reader.'], false);
        $response->assertSee('Setting up this phone.')->assertSee('Connect once to set up your badge.')->assertSee('Sign in to set up your badge.')->assertSee('Set up this phone again');
        $response->assertSee('This browser cannot show a badge. Update it to its newest version. Until then, use your access card at the reader.');
        $this->assertMatchesRegularExpression('#<script src="/assets/vendor/qrcode-generator/qrcode\.js\?v=\d+" defer></script>\s*<script src="/assets/portal/badge\.js\?v=\d+" data-mh-badge="page" data-enroll-address="/portal/badge/enrollments" data-enrollment-address="/portal/badge/enrollments" data-time-address="/portal/badge/time" defer></script>#', $html, 'The encoder loads before the badge\'s script, both from the frontend.');
        $this->assertSame([], $this->api->callsBesideTheOrganization(), 'It reads nothing but the organization\'s name.');
        $this->assertSame('kept for the next page', $this->app->make('session.store')->get('badgeSample'), 'It opens no session, so it uses up nothing kept for the next page.');
    }

    public function test_the_badge_page_names_the_manifest_and_registers_the_worker_as_every_portal_page_does(): void
    {
        $html = (string) $this->get('/portal/badge')->assertOk()->getContent();

        $this->assertStringContainsString('<link rel="manifest" href="/portal/manifest.webmanifest">', $html);
        $this->assertMatchesRegularExpression('#<script src="/assets/portal/portal\.js\?v=\d+" data-service-worker="/portal/serviceWorker\.js\?v=\d+" data-worker-scope="/portal" data-update-browser="/portal/updateBrowser" defer></script>#', $html);
    }

    public function test_the_time_is_the_frontends_clock_in_milliseconds_answered_to_anyone_and_never_stored(): void
    {
        $now = new \DateTimeImmutable('@1900000000.250');
        $this->travelTo($now);

        $response = $this->get('/portal/badge/time');

        self::assertGenericAnswer($response, 'application/json');
        $response->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame(['now' => 1_900_000_000_250], $response->json());
        $this->assertSame([], $this->api->calls);
    }

    public function test_enrolling_enrolls_the_signed_in_persons_phone_with_its_key_and_the_browsers_name(): void
    {
        $this->signInAsMember(['displayName' => 'Ada Sample']);
        $this->api->answer('POST', '/api/v1/people/'.$this->personId.'/badgeEnrollments', 201, self::enrollment('thisPhone', 'Safari on iPhone'));

        $response = $this->postJson('/portal/badge/enrollments', ['publicKey' => self::KEY], ['User-Agent' => self::PHONE]);

        $response->assertStatus(201)->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame(['personId' => $this->personId, 'enrollmentId' => A::id('thisPhone'), 'name' => 'Ada Sample'], $response->json());
        $calls = $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/badgeEnrollments');
        $this->assertCount(1, $calls);
        $this->assertSame(['publicKey' => self::KEY, 'name' => DeviceName::of(self::PHONE)], $calls[0]['body']);
        $this->assertSame('Safari on iPhone', DeviceName::of(self::PHONE));
        $this->assertSame('badge-'.self::KEY, $calls[0]['headers']['Idempotency-Key'] ?? null, 'A repeat with the same key answers the first enrollment.');
    }

    public function test_the_cap_and_any_other_refusal_are_answered_as_their_code_and_the_sentence_for_the_person(): void
    {
        $this->signInAsMember();
        $this->api->answer('POST', '/api/v1/people/'.$this->personId.'/badgeEnrollments', 422, A::refusal('badgeEnrollmentLimitReached', 'You have enrolled the most phones allowed. Revoke one first.'));
        $this->api->answer('POST', '/api/v1/people/'.$this->personId.'/badgeEnrollments', 409, A::refusal('publicKeyTaken', 'That key is enrolled already.'));

        $cap = $this->postJson('/portal/badge/enrollments', ['publicKey' => self::KEY]);
        $taken = $this->postJson('/portal/badge/enrollments', ['publicKey' => self::KEY]);

        $cap->assertStatus(422)->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame(['refused' => 'badgeEnrollmentLimitReached', 'message' => 'You have enrolled the most phones allowed. Revoke one first.'], $cap->json());
        $this->assertSame('publicKeyTaken', $taken->json('refused'));
        $this->assertStringNotContainsString('developer', (string) $cap->getContent(), 'The developer\'s message is never given.');
    }

    public function test_a_key_of_another_shape_is_refused_before_the_api_is_asked(): void
    {
        $this->signInAsMember();

        foreach ([['publicKey' => substr(self::KEY, 0, 42)], ['publicKey' => self::KEY.'A'], ['publicKey' => str_replace('-', '+', self::KEY)], ['publicKey' => 7], []] as $body) {
            $this->postJson('/portal/badge/enrollments', $body)->assertStatus(400)->assertJsonPath('refused', 'malformed');
        }

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/badgeEnrollments'));
    }

    public function test_with_nobody_signed_in_nothing_is_enrolled_and_the_browser_is_sent_to_sign_in(): void
    {
        $response = $this->postJson('/portal/badge/enrollments', ['publicKey' => self::KEY]);

        $response->assertRedirect();
        $this->assertStringContainsString('/signIn', (string) $response->headers->get('Location'));
        $this->assertSame([], $this->api->callsBesideTheOrganization());
    }

    public function test_enrolling_passes_the_forgery_check_by_the_browsers_same_origin_mark_alone(): void
    {
        // Laravel leaves the check out where the application's environment is testing; this test runs the
        // frontend's own check as a host runs it. The badge page holds no forgery secret, so the browser's
        // own mark is what lets the script's request through.
        $this->app['env'] = 'production';
        $this->assertFalse($this->app->runningUnitTests());
        $this->signInAsMember();
        $this->api->answer('POST', '/api/v1/people/'.$this->personId.'/badgeEnrollments', 201, self::enrollment('thisPhone', 'Phone'));
        $path = '/api/v1/people/'.$this->personId.'/badgeEnrollments';

        foreach (['cross-site', 'same-site', 'none', null] as $site) {
            $this->postJson('/portal/badge/enrollments', ['publicKey' => self::KEY], $site === null ? [] : ['Sec-Fetch-Site' => $site])->assertStatus(419);
        }
        $this->assertSame([], $this->api->callsTo('POST', $path), 'Refused before any call.');

        $this->postJson('/portal/badge/enrollments', ['publicKey' => self::KEY], ['Sec-Fetch-Site' => 'same-origin'])->assertStatus(201);
        $this->assertCount(1, $this->api->callsTo('POST', $path), 'A request the browser marks as from the same origin passes it.');
    }

    public function test_a_phone_is_enrolled_while_the_persons_own_list_holds_it_not_revoked(): void
    {
        $this->signInAsMember();
        $list = '/api/v1/people/'.$this->personId.'/badgeEnrollments';
        $this->api->fallback('GET', $list, 200, ['items' => [self::enrollment('otherPhone', 'Chrome on Android'), self::enrollment('oldPhone', 'Phone', A::MOMENT)], 'previousCursor' => null, 'nextCursor' => 'second']);

        $other = $this->getJson('/portal/badge/enrollments/'.A::id('otherPhone'));
        $old = $this->getJson('/portal/badge/enrollments/'.A::id('oldPhone'));

        $other->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame(['personId' => $this->personId, 'enrolled' => true], $other->json());
        $this->assertSame(['personId' => $this->personId, 'enrolled' => false], $old->json(), 'A revoked phone is not enrolled.');
    }

    public function test_a_phone_not_among_the_persons_own_is_not_enrolled_after_every_page_is_read(): void
    {
        $this->signInAsMember();
        $list = '/api/v1/people/'.$this->personId.'/badgeEnrollments';
        $this->api->answer('GET', $list, 200, ['items' => [self::enrollment('otherPhone', 'Chrome on Android')], 'previousCursor' => null, 'nextCursor' => 'second']);
        $this->api->answer('GET', $list, 200, ['items' => [self::enrollment('oldPhone', 'Phone')], 'previousCursor' => null, 'nextCursor' => null]);

        $answer = $this->getJson('/portal/badge/enrollments/'.A::id('someoneElses'));

        $this->assertSame(['personId' => $this->personId, 'enrolled' => false], $answer->json());
        $calls = $this->api->callsTo('GET', $list);
        $this->assertCount(2, $calls);
        $this->assertSame('second', $calls[1]['query']['cursor'] ?? null);
    }

    public function test_every_portal_page_loads_the_badges_script_with_the_person_and_shows_the_button(): void
    {
        $this->signInAsMember(['displayName' => 'Ada Sample']);
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/signInSessions', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/badgeEnrollments', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/personalTokens', 200, A::list([]));

        $html = (string) $this->get('/portal/security')->getContent();

        $this->assertMatchesRegularExpression('#<script src="/assets/portal/badge\.js\?v=\d+" data-mh-badge="portal" data-person-id="'.$this->personId.'" data-person-name="Ada Sample" data-enroll-address="/portal/badge/enrollments" defer></script>#', $html);
        $this->assertMatchesRegularExpression('#<div class="mh-header__actions">\s*<a class="mh-badge-button" href="/portal/badge" aria-label="Show my membership QR code" data-testid="badgeButton">#', $html, 'The button stands first on the right of the header.');
        $this->assertSame(1, substr_count($html, 'data-testid="badgeButton"'));
    }

    public function test_the_offline_page_shows_the_button_and_loads_no_script_that_enrolls(): void
    {
        $html = (string) $this->get('/portal/offline')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<div class="mh-header__actions">\s*<a class="mh-badge-button" href="/portal/badge" aria-label="Show my membership QR code" data-testid="badgeButton">#', $html);
        $this->assertStringNotContainsString('data-mh-badge="portal"', $html);
        $this->assertStringNotContainsString('data-person-id', $html);
    }

    public function test_the_badges_script_makes_the_key_not_extractable_and_draws_the_code_with_dom_methods(): void
    {
        $script = (string) file_get_contents(public_path(PortalShell::BADGE_SCRIPT));

        $this->assertStringContainsString("generateKey({ name: 'Ed25519' }, false, ['sign', 'verify'])", $script, 'The private key cannot be exported (D99).');
        $this->assertStringContainsString("exportKey('raw', pair.publicKey)", $script, 'Only the public key is ever exported.');
        $this->assertSame(1, substr_count($script, 'exportKey('));
        $this->assertStringContainsString("const PREFIX = 'mb.v1.';", $script);
        $this->assertStringContainsString("personId + '|' + enrollmentId + '|' + issuedAt", $script, 'The payload is the server\'s.');
        $this->assertStringContainsString('const TURN = 8000;', $script, 'A new code every 8 seconds.');
        $this->assertStringContainsString("window.qrcode(0, 'L')", $script, 'At error correction L, in the smallest version that holds it.');
        $this->assertStringContainsString("createElementNS(SVG, 'path')", $script);
        $this->assertDoesNotMatchRegularExpression('/innerHTML|outerHTML|insertAdjacentHTML|\.style\b|createSvgTag|createImgTag|createDataURL/', $script, 'Nothing is built from text and no style is set.');
        $this->assertDoesNotMatchRegularExpression('/localStorage|sessionStorage/', $script, 'The badge is kept in the browser\'s own database alone.');
        $this->assertStringContainsString("navigator.wakeLock.request('screen')", $script);
    }

    public function test_the_badge_page_says_it_is_offline_only_while_the_browser_reports_no_network(): void
    {
        $html = (string) $this->get('/portal/badge')->getContent();
        $script = (string) file_get_contents(public_path(PortalShell::BADGE_SCRIPT));

        $this->assertSame(1, preg_match('#<div class="mh-badge__notice mt-3" role="status" data-testid="badgeNotice">.*?</div>\s*<h1#s', $html, $notice), 'The line is among the notices, read aloud.');
        $this->assertStringContainsString('<p class="mb-0" data-mh-badge-network hidden>You are offline. Your badge still works.</p>', $notice[0] ?? '');
        $this->assertStringContainsString('<p class="mb-0" data-mh-badge-install hidden>Add this site to your home screen to keep your badge: tap Share, then Add to Home Screen.</p>', $notice[0] ?? '');
        $this->assertStringContainsString('network.hidden = !(shown && navigator.onLine === false);', $script, 'Shown only while a code is shown and the browser reports no network.');
        $this->assertStringContainsString("window.addEventListener('online', networkNotice);", $script);
        $this->assertStringContainsString("window.addEventListener('offline', networkNotice);", $script);
    }

    public function test_the_sign_out_script_forgets_the_badge_and_names_its_enrollment_for_the_frontend_to_revoke(): void
    {
        $script = (string) file_get_contents(public_path('assets/signOut.js'));
        $badge = (string) file_get_contents(public_path(PortalShell::BADGE_SCRIPT));

        $this->assertStringContainsString("const FIELD = '".BadgeSignOut::FIELD."';", $script);
        $this->assertStringContainsString('store.delete(BADGE_RECORD);', $script);
        foreach (["DATABASE = 'mhBadge';", "STORE = 'badge';", "RECORD = 'phone';"] as $name) {
            $this->assertStringContainsString('const BADGE_'.$name, $script);
            $this->assertStringContainsString('const '.$name, $badge, 'Both scripts name the same record.');
        }
    }

    public function test_the_worker_keeps_the_badge_page_beside_the_offline_page_and_answers_it_from_its_store_first(): void
    {
        $source = (string) file_get_contents(public_path(PortalShell::WORKER));

        $this->assertStringContainsString("var BADGE = '/portal/badge';", $source);
        $this->assertStringContainsString('var PAGES = [OFFLINE, BADGE];', $source);
        $this->assertMatchesRegularExpression("#if \(request\.mode === 'navigate' && address\.pathname === BADGE\) \{\s*event\.respondWith\(caches\.open\(STORE\)\.then\(function \(store\) \{\s*return store\.match\(BADGE\);\s*\}\)\.then\(function \(page\) \{\s*return page \|\| fetch\(request\);#", $source);
    }

    /**
     * Assert that an answer of the badge's generic routes is given to anyone, with no cookie, under the
     * policy headers, as a type.
     *
     * @param  TestResponse<Response>  $response  The answer.
     * @param  string  $type  Its content type.
     */
    private static function assertGenericAnswer(TestResponse $response, string $type): void
    {
        $response->assertOk();
        $response->assertHeader('Content-Type', $type);
        $response->assertHeader('Content-Security-Policy', ContentSecurityHeaders::POLICY);
        self::assertSame([], $response->headers->getCookies(), 'It sets no cookie.');
        $html = (string) $response->getContent();
        self::assertDoesNotMatchRegularExpression('/<script(?![^>]*\ssrc=)[^>]*>/i', $html, 'No inline script.');
        self::assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $html, 'No style attribute.');
    }

    /**
     * An enrollment as the API answers it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  What it is listed by.
     * @param  ?string  $revokedAt  When it was revoked; null for not.
     * @return array<string, mixed>
     */
    private static function enrollment(string $word, string $name, ?string $revokedAt = null): array
    {
        return ['id' => A::id($word), 'etag' => '"r5b96583804e4469fd3c2c2436d836e97"', 'name' => $name, 'createdAt' => A::MOMENT, 'lastUsedAt' => null, 'revokedAt' => $revokedAt];
    }
}
