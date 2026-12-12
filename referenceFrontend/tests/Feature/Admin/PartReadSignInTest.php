<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Middleware\StartBrowserSession;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * A part of a page reading itself again while it waits for one thing to settle (the header
 * MH-Read-Again, public/assets/parts.js) is an ordinary request for sign-in (docs/design.md SEC-21):
 * sent here to the Hardware page, whose calls are few, through the whole frontend and its real
 * transport, the API scripted from the contract. Its calls carry no mark of their own; with nobody
 * signed in it is sent to sign in, and a call refused for the second factor begins the dialog, each as
 * the same page loaded without the header is. The script then loads the page whole, which shows what
 * the read met. The renewal of a token by such a read is held by SignInOnTheFrontendTest.
 */
final class PartReadSignInTest extends SystemScreenTestCase
{
    /** A signed-in page, read as a wait's read is sent. */
    private const string PAGE = '/admin/hardware';

    /** The header a part's read is sent with. */
    private const array PART_READ = [StartBrowserSession::READ_AGAIN_HEADER => 'hardwareList'];

    public function test_a_part_s_read_is_drawn_as_the_page_and_no_call_carries_a_mark(): void
    {
        $this->hardwareShown();

        $read = $this->get(self::PAGE, self::PART_READ)->assertOk();

        $this->assertStringContainsString('id="hardwareList"', (string) $read->getContent());
        $this->assertNotEmpty(Http::recorded());
        foreach (Http::recorded() as [$sent]) {
            $this->assertSame([], $sent->header(StartBrowserSession::READ_AGAIN_HEADER), $sent->url());
        }
    }

    public function test_a_part_s_read_with_nobody_signed_in_is_sent_to_sign_in_as_a_page_load_is(): void
    {
        $read = $this->get(self::PAGE, self::PART_READ);
        $load = $this->get(self::PAGE);

        $read->assertRedirect(route('signIn.start', ['returnTo' => self::PAGE], false));
        $this->assertSame($load->headers->get('Location'), $read->headers->get('Location'));
    }

    public function test_second_factor_needed_on_a_part_s_read_begins_the_dialog_as_a_page_load_does(): void
    {
        $this->signInHolding(PermissionKey::AccessHardwareView);
        $this->refuse('GET', '/api/v1/hardware', 403, 'secondFactorNeeded', 'Give your second factor again.');
        $this->respond('GET', '/api/v1/hardwareReleases', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->respond('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps', 200, ['state' => 'ask', 'ways' => ['authenticatorCode'], 'passkeyOptions' => null, 'elsewhere' => false]);

        $read = $this->get(self::PAGE, self::PART_READ);

        self::assertDrawsTheDialog($read);
        $this->assertCount(1, $this->sent('POST', '/api/v1/frontendReauthentications/secondFactorAgainSteps'));
    }

    /**
     * Sign in a person who may see hardware, and script the page's list with nothing in it.
     */
    private function hardwareShown(): void
    {
        $this->signInHolding(PermissionKey::AccessHardwareView);
        $this->respond('GET', '/api/v1/hardware', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->respond('GET', '/api/v1/hardwareReleases', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
    }

    /**
     * Assert that an answer is the page refused, with the dialog that confirms it is you drawn over it.
     *
     * @param  TestResponse<Response>  $read  The answer.
     */
    private static function assertDrawsTheDialog(TestResponse $read): void
    {
        $read->assertForbidden()->assertSee('Give your second factor again.')->assertSee('data-testid="confirmDialog"', false);
    }
}
