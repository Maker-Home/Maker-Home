<?php

declare(strict_types=1);

namespace Tests\Unit\SecondFactorPages;

use App\Models\SignIn\SignInSession;
use App\Support\SecondFactor\NewAuthenticator;
use App\Support\SecondFactorPages\AgainReturn;
use App\Support\SecondFactorPages\ChangeProof;
use App\Support\SecondFactorPages\KeptInBrowser;
use App\Support\SecondFactorPages\WaitingSetUp;
use Carbon\CarbonImmutable;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\TestCase;

/**
 * What the second factor's pages keep in a browser's session (docs/design.md SEC-59, SEC-2): a factor
 * given for a change counts once, for its own sign-in session, within its time; a set-up waits for its
 * own sign-in session and kind, within its time; a passkey's challenge and new recovery codes are read
 * once.
 */
final class BrowserKeepingTest extends TestCase
{
    private Store $browser;

    private CarbonImmutable $now;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->browser = new Store('test', new ArraySessionHandler(10));
        $this->now = CarbonImmutable::now()->utc();
    }

    public function test_a_change_proof_counts_once_for_its_own_change_and_session_within_its_time(): void
    {
        $session = $this->session('AAAAAAAAAAAAAAAAAAAAAA');
        $other = $this->session('BBBBBBBBBBBBBBBBBBBBBB');
        $codes = '/signIn/security/secondFactor/recoveryCodes';

        ChangeProof::keep($this->browser, $session, $codes, $this->now);
        $this->assertFalse(ChangeProof::take($this->browser, $session, '/signIn/security/password', $this->now), 'Another change.');
        $this->assertTrue(ChangeProof::take($this->browser, $session, $codes, $this->now->addSeconds(ChangeProof::LIFE_SECONDS - 1)), 'Kept for its own change all along.');
        $this->assertFalse(ChangeProof::take($this->browser, $session, $codes, $this->now), 'Used up.');

        ChangeProof::keep($this->browser, $session, $codes, $this->now);
        $this->assertFalse(ChangeProof::take($this->browser, $other, $codes, $this->now), 'Another session\'s.');
        ChangeProof::keep($this->browser, $session, $codes, $this->now);
        $this->assertFalse(ChangeProof::take($this->browser, $session, $codes, $this->now->addSeconds(ChangeProof::LIFE_SECONDS)), 'Run out.');
    }

    public function test_the_change_asked_for_is_named_and_leads_back_to_the_page_its_form_is_on(): void
    {
        $session = $this->session('AAAAAAAAAAAAAAAAAAAAAA');
        $removal = '/signIn/security/secondFactor/passkeys/CCCCCCCCCCCCCCCCCCCCCC/remove';

        ChangeProof::ask($this->browser, $session, $removal, $this->now);

        $this->assertSame($removal, ChangeProof::asked($this->browser, $session, $this->now));
        $this->assertNull(ChangeProof::asked($this->browser, $this->session('BBBBBBBBBBBBBBBBBBBBBB'), $this->now));
        $this->assertNull(ChangeProof::asked($this->browser, $session, $this->now->addSeconds(ChangeProof::ASKED_SECONDS)));
        $this->assertSame('Remove the passkey or security key you chose', ChangeProof::describe($removal));
        $this->assertSame('Change your password', ChangeProof::describe('/signIn/security/password'));
        $this->assertSame('/signIn/security/secondFactor', ChangeProof::returnAddress($removal));
        $this->assertSame('/signIn/security', ChangeProof::returnAddress('/signIn/security/password'));
        $this->assertSame('/signIn/security', ChangeProof::returnAddress('https://elsewhere.example.org/signIn/security/secondFactor/x'));
    }

    public function test_a_set_up_waits_for_its_own_session_and_kind_within_its_time(): void
    {
        $session = $this->session('AAAAAAAAAAAAAAAAAAAAAA');
        $app = new NewAuthenticator('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP', 'otpauth://totp/x?secret=JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP');

        WaitingSetUp::authenticator($this->browser, $session, $app, false, $this->now);
        $this->assertTrue(WaitingSetUp::begunWithoutSecondFactor($this->browser, $session, $this->now));

        $this->assertEquals($app, WaitingSetUp::authenticatorOf($this->browser, $session, $this->now->addSeconds(WaitingSetUp::LIFE_SECONDS - 1)));
        $this->assertFalse(WaitingSetUp::passkeyWaits($this->browser, $session, $this->now), 'Another kind.');
        $this->assertNull(WaitingSetUp::authenticatorOf($this->browser, $this->session('BBBBBBBBBBBBBBBBBBBBBB'), $this->now));
        WaitingSetUp::passkey($this->browser, $session, true, $this->now);
        $this->assertTrue(WaitingSetUp::passkeyWaits($this->browser, $session, $this->now));
        $this->assertFalse(WaitingSetUp::begunWithoutSecondFactor($this->browser, $session, $this->now), 'Begun with a second factor.');
        $this->assertFalse(WaitingSetUp::begunWithoutSecondFactor($this->browser, $this->session('BBBBBBBBBBBBBBBBBBBBBB'), $this->now), 'None waits for another session.');
        $this->assertNull(WaitingSetUp::authenticatorOf($this->browser, $session, $this->now), 'A passkey replaced the app.');
        $this->assertFalse(WaitingSetUp::passkeyWaits($this->browser, $session, $this->now->addSeconds(WaitingSetUp::LIFE_SECONDS)));
        $this->assertFalse(WaitingSetUp::passkeyWaits($this->browser, $session, $this->now), 'Once run out, it is gone.');
    }

    public function test_a_challenge_and_new_recovery_codes_are_read_once(): void
    {
        KeptInBrowser::keepCeremony($this->browser, 'signIn', '{"challenge":"abc"}');
        $session = $this->session('AAAAAAAAAAAAAAAAAAAAAA');
        KeptInBrowser::keepRecoveryCodes($this->browser, $session, ['aaaaa-bbbbb-ccccc-ddddd'], $this->now);

        $this->assertNull(KeptInBrowser::takeCeremony($this->browser, 'proof'), 'Each step keeps its own.');
        $this->assertSame('{"challenge":"abc"}', KeptInBrowser::takeCeremony($this->browser, 'signIn'));
        $this->assertNull(KeptInBrowser::takeCeremony($this->browser, 'signIn'));
        $this->assertSame(['aaaaa-bbbbb-ccccc-ddddd'], KeptInBrowser::takeRecoveryCodes($this->browser, $session, $this->now->addSeconds(KeptInBrowser::RECOVERY_CODES_SECONDS - 1)));
        $this->assertSame([], KeptInBrowser::takeRecoveryCodes($this->browser, $session, $this->now));
    }

    public function test_new_recovery_codes_are_shown_only_to_their_own_sign_in_session_within_their_time_and_then_forgotten(): void
    {
        $session = $this->session('AAAAAAAAAAAAAAAAAAAAAA');

        KeptInBrowser::keepRecoveryCodes($this->browser, $session, ['aaaaa-bbbbb-ccccc-ddddd'], $this->now);
        $this->assertSame([], KeptInBrowser::takeRecoveryCodes($this->browser, $this->session('BBBBBBBBBBBBBBBBBBBBBB'), $this->now), 'Another sign-in session.');
        $this->assertSame([], KeptInBrowser::takeRecoveryCodes($this->browser, $session, $this->now), 'Forgotten once another asked.');
        KeptInBrowser::keepRecoveryCodes($this->browser, $session, ['aaaaa-bbbbb-ccccc-ddddd'], $this->now);
        $this->assertSame([], KeptInBrowser::takeRecoveryCodes($this->browser, $session, $this->now->addSeconds(KeptInBrowser::RECOVERY_CODES_SECONDS)), 'Run out.');
    }

    public function test_new_recovery_codes_are_known_to_wait_for_their_own_session_until_they_are_shown(): void
    {
        $session = $this->session('AAAAAAAAAAAAAAAAAAAAAA');

        $this->assertFalse(KeptInBrowser::recoveryCodesWait($this->browser, $session, $this->now));
        KeptInBrowser::keepRecoveryCodes($this->browser, $session, ['aaaaa-bbbbb-ccccc-ddddd'], $this->now);
        $this->assertTrue(KeptInBrowser::recoveryCodesWait($this->browser, $session, $this->now));
        $this->assertTrue(KeptInBrowser::recoveryCodesWait($this->browser, $session, $this->now), 'Asking leaves them kept.');
        $this->assertFalse(KeptInBrowser::recoveryCodesWait($this->browser, $this->session('BBBBBBBBBBBBBBBBBBBBBB'), $this->now));
        $this->assertFalse(KeptInBrowser::recoveryCodesWait($this->browser, $session, $this->now->addSeconds(KeptInBrowser::RECOVERY_CODES_SECONDS)));
        KeptInBrowser::takeRecoveryCodes($this->browser, $session, $this->now);
        $this->assertFalse(KeptInBrowser::recoveryCodesWait($this->browser, $session, $this->now), 'Shown, so gone.');
    }

    public function test_a_way_back_keeps_on_while_its_step_is_open_and_is_known_to_have_run_out(): void
    {
        $session = $this->session('AAAAAAAAAAAAAAAAAAAAAA');
        AgainReturn::keep($this->browser, $session, 'https://client.example.org/back', 'state-of-the-sample-client', $this->now);

        AgainReturn::keepOn($this->browser, $session, $this->now->addSeconds(AgainReturn::LIFE_SECONDS - 1));

        $later = $this->now->addSeconds(2 * AgainReturn::LIFE_SECONDS - 2);
        $this->assertSame('https://client.example.org/back?state=state-of-the-sample-client', AgainReturn::waiting($this->browser, $session, $later), 'Its time started again.');
        $this->assertFalse(AgainReturn::ranOut($this->browser, $session, $later));
        $past = $this->now->addSeconds(2 * AgainReturn::LIFE_SECONDS);
        AgainReturn::keepOn($this->browser, $session, $past);
        $this->assertNull(AgainReturn::waiting($this->browser, $session, $past), 'One that ran out is not kept on.');
        $this->assertTrue(AgainReturn::ranOut($this->browser, $session, $past));
        $this->assertFalse(AgainReturn::ranOut($this->browser, $this->session('BBBBBBBBBBBBBBBBBBBBBB'), $past), 'Another session\'s.');
    }

    /**
     * A sign-in session that is only its public id.
     *
     * @param  string  $publicId  Its id.
     */
    private function session(string $publicId): SignInSession
    {
        $session = new SignInSession;
        $session->public_id = $publicId;

        return $session;
    }
}
