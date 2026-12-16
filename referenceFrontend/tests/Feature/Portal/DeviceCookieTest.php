<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Services\Portal\DeviceId;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * This browser's device id (App\Http\Middleware\KeepDeviceId, App\Services\Portal\DeviceId; docs/design.md
 * ACC-26): a page of the portal gives a browser that has none a random id in the cookie
 * `__Host-mhDevice`, kept a year and written again with each answer; a browser keeps the id it holds, and
 * one of another shape is replaced; enrolling a phone sends the id the browser holds as the device the
 * enrollment is for, and none where it holds none yet; and signing out leaves it.
 */
final class DeviceCookieTest extends PortalTestCase
{
    /** A phone's public key as the badge's script sends it. */
    private const string KEY = '7fx1GktXkGDv-ESES_BBZgOQYMWYmRAFZGBsULhpgcE';

    /** A device id a browser holds. */
    private const string HELD = 'q7Lm2Xc9Rt4Vb8Nk3Hs6Wd';

    public function test_a_portal_page_gives_a_browser_with_none_a_device_id_kept_a_year(): void
    {
        $now = new \DateTimeImmutable('@1900000000');
        $this->travelTo($now);

        $response = $this->get('/portal');

        $cookie = self::deviceCookie($response);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{22}$/', (string) $response->getCookie(DeviceId::COOKIE)?->getValue());
        $this->assertTrue($cookie->isSecure());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('/', $cookie->getPath());
        $this->assertNull($cookie->getDomain());
        $this->assertSame(Cookie::SAMESITE_LAX, $cookie->getSameSite());
        $this->assertSame($now->getTimestamp() + 31_536_000, $cookie->getExpiresTime());
    }

    public function test_a_browser_keeps_its_id_on_each_answer_and_one_of_another_shape_is_replaced(): void
    {
        $this->signInAsMember();
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/badgeEnrollments', 200, A::list([]));
        $first = $this->getJson('/portal/badge/enrollments/'.A::id('thisPhone'));
        $made = (string) $first->getCookie(DeviceId::COOKIE)?->getValue();

        $again = $this->withCredentials()->withCookie(DeviceId::COOKIE, $made)->getJson('/portal/badge/enrollments/'.A::id('thisPhone'));
        $odd = $this->withCredentials()->withCookie(DeviceId::COOKIE, 'not-an-id')->getJson('/portal/badge/enrollments/'.A::id('thisPhone'));

        $this->assertSame($made, $again->getCookie(DeviceId::COOKIE)?->getValue(), 'The id held is written again, unchanged.');
        $replaced = (string) $odd->getCookie(DeviceId::COOKIE)?->getValue();
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{22}$/', $replaced);
        $this->assertNotSame($made, $replaced);
    }

    public function test_enrolling_sends_the_id_the_browser_holds_and_none_where_it_holds_none(): void
    {
        $this->signInAsMember();
        $path = '/api/v1/people/'.$this->personId.'/badgeEnrollments';
        $this->api->fallback('POST', $path, 201, ['id' => A::id('thisPhone'), 'etag' => '"r5b96583804e4469fd3c2c2436d836e97"', 'name' => 'Phone', 'createdAt' => A::MOMENT, 'lastUsedAt' => null, 'revokedAt' => null]);

        $this->withCredentials()->withCookie(DeviceId::COOKIE, self::HELD)->postJson('/portal/badge/enrollments', ['publicKey' => self::KEY])->assertStatus(201);
        $this->withCredentials()->withCookie(DeviceId::COOKIE, '')->postJson('/portal/badge/enrollments', ['publicKey' => self::KEY])->assertStatus(201);

        $calls = $this->api->callsTo('POST', $path);
        $this->assertCount(2, $calls);
        $this->assertSame(self::HELD, $calls[0]['body']['deviceId'] ?? null);
        $second = $calls[1]['body'];
        $this->assertIsArray($second);
        $this->assertArrayNotHasKey('deviceId', $second, 'A browser with no id yet enrolls with none.');
    }

    public function test_signing_out_leaves_the_device_id(): void
    {
        $this->api->respond('POST', '/api/v1/frontendSignIns/signOuts', 204);

        $response = $this->withCookie(DeviceId::COOKIE, self::HELD)->post('/sign-out');

        $response->assertRedirect();
        $this->assertNull($response->getCookie(DeviceId::COOKIE), 'Sign-out neither sets nor takes away the device id.');
        $script = (string) file_get_contents(public_path('assets/signOut.js'));
        $this->assertStringNotContainsString('mhDevice', $script, 'The sign-out script forgets nothing of the device id.');
    }

    /**
     * The device id's cookie an answer set.
     *
     * @param  TestResponse<Response>  $response  The answer.
     */
    private static function deviceCookie(TestResponse $response): Cookie
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === DeviceId::COOKIE) {
                return $cookie;
            }
        }
        self::fail('The answer sets no device id.');
    }
}
