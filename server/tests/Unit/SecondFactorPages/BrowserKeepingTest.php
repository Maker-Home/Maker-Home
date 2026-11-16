<?php

declare(strict_types=1);

namespace Tests\Unit\SecondFactorPages;

use App\Models\SignIn\SignInSession;
use App\Support\SecondFactor\NewAuthenticator;
use App\Support\SecondFactorPages\AgainReturn;
use App\Support\SecondFactorPages\ChangeReauthentication;
use App\Support\SecondFactorPages\KeptInBrowser;
use App\Support\SecondFactorPages\RemovedFactor;
use App\Support\SecondFactorPages\SecondPress;
use App\Support\SecondFactorPages\SetUpReturn;
use App\Support\SecondFactorPages\WaitingSetUp;
use Carbon\CarbonImmutable;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\TestCase;

/**
 * What the second factor's pages keep in a browser's session (docs/design.md SEC-59, SEC-2): a factor
 * given for a change counts once, for its own sign-in session, within its time; a set-up waits for its
 * own sign-in session and type, within its time; a passkey's challenge and new recovery codes are read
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

    public function test_a_change_reauthentication_counts_once_for_its_own_change_and_session_within_its_time(): void
    {
        $session = $this->session('AAAAAAAAAAAAAAAAAAAAAA');
        $other = $this->session('BBBBBBBBBBBBBBBBBBBBBB');
        $codes = '/signIn/security/secondFactor/recoveryCodes';

        ChangeReauthentication::keep($this->browser, $session, $codes, $this->now);
        $this->assertFalse(ChangeReauthentication::take($this->browser, $session, '/signIn/security/password', $this->now), 'Another change.');
        $this->assertTrue(ChangeReauthentication::take($this->browser, $session, $codes, $this->now->addSeconds(ChangeReauthentication::LIFE_SECONDS - 1)), 'Kept for its own change all along.');
        $this->assertFalse(ChangeReauthentication::take($this->browser, $session, $codes, $this->now), 'Used up.');

        ChangeReauthentication::keep($this->browser, $session, $codes, $this->now);
        $this->assertFalse(ChangeReauthentication::take($this->browser, $other, $codes, $this->now), 'Another session\'s.');
        ChangeReauthentication::keep($this->browser, $session, $codes, $this->now);
        $this->assertFalse(ChangeReauthentication::take($this->browser, $session, $codes, $this->now->addSeconds(ChangeReauthentication::LIFE_SECONDS)), 'Run out.');
    }

    public function test_the_change_asked_for_is_named_and_leads_back_to_the_page_its_form_is_on(): void
    {
        $session = $this->session('AAAAAAAAAAAAAAAAAAAAAA');
        $removal = '/signIn/security/secondFactor/passkeys/CCCCCCCCCCCCCCCCCCCCCC/remove';

        ChangeReauthentication::ask($this->browser, $session, $removal, $this->now);

        $this->assertSame($removal, ChangeReauthentication::asked($this->browser, $session, $this->now));
        $this->assertNull(ChangeReauthentication::asked($this->browser, $this->session('BBBBBBBBBBBBBBBBBBBBBB'), $this->now));
        $this->assertNull(ChangeReauthentication::asked($this->browser, $session, $this->now->addSeconds(ChangeReauthentication::ASKED_SECONDS)));
        $this->assertSame('Remove the passkey or security key you chose', ChangeReauthentication::describe($removal));
        $this->assertSame('Change your password', ChangeReauthentication::describe('/signIn/security/password'));
        $this->assertSame('/signIn/security/secondFactor', ChangeReauthentication::returnAddress($removal));
        $this->assertSame('/signIn/security', ChangeReauthentication::returnAddress('/signIn/security/password'));
        $this->assertSame('/signIn/security', ChangeReauthentication::returnAddress('https://elsewhere.example.org/signIn/security/secondFactor/x'));
    }

    public function test_a_set_up_waits_for_its_own_session_and_type_within_its_time(): void
    {
        $session = $this->session('AAAAAAAAAAAAAAAAAAAAAA');
        $app = new NewAuthenticator('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP', 'otpauth://totp/x?secret=JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP');

        WaitingSetUp::authenticator($this->browser, $session, $app, false, $this->now);
        $this->assertTrue(WaitingSetUp::begunWithoutSecondFactor($this->browser, $session, $this->now));

        $this->assertEquals($app, WaitingSetUp::authenticatorOf($this->browser, $session, $this->now->addSeconds(WaitingSetUp::LIFE_SECONDS - 1)));
        $this->assertFalse(WaitingSetUp::passkeyWaits($this->browser, $session, $this->now), 'Another type.');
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
        KeptInBrowser::keepRecoveryCodes($this->browser, $session, ['aaaaa-bbbbb-ccccc-ddddd'], true, $this->now);

        $this->assertNull(KeptInBrowser::takeCeremony($this->browser, 'reauthentication'), 'Each step keeps its own.');
        $this->assertSame('{"challenge":"abc"}', KeptInBrowser::takeCeremony($this->browser, 'signIn'));
        $this->assertNull(KeptInBrowser::takeCeremony($this->browser, 'signIn'));
        $later = $this->now->addSeconds(KeptInBrowser::RECOVERY_CODES_SECONDS - 1);
        $this->assertSame(['codes' => ['aaaaa-bbbbb-ccccc-ddddd'], 'firstSetUp' => true, 'done' => null, 'status' => null], KeptInBrowser::recoveryCodesToShow($this->browser, $session, $later));
        KeptInBrowser::shownRecoveryCodes($this->browser, '/signIn/security/secondFactor', null, $later);
        $this->assertNull(KeptInBrowser::recoveryCodesToShow($this->browser, $session, $later), 'Shown, a reload shows nothing.');
    }

    public function test_new_recovery_codes_are_shown_only_to_their_own_sign_in_session_within_their_time_and_then_forgotten(): void
    {
        $session = $this->session('AAAAAAAAAAAAAAAAAAAAAA');

        KeptInBrowser::keepRecoveryCodes($this->browser, $session, ['aaaaa-bbbbb-ccccc-ddddd'], false, $this->now);
        $this->assertNull(KeptInBrowser::recoveryCodesToShow($this->browser, $this->session('BBBBBBBBBBBBBBBBBBBBBB'), $this->now), 'Another sign-in session.');
        $this->assertNull(KeptInBrowser::recoveryCodesToShow($this->browser, $session, $this->now), 'Forgotten once another asked.');
        KeptInBrowser::keepRecoveryCodes($this->browser, $session, ['aaaaa-bbbbb-ccccc-ddddd'], false, $this->now);
        $this->assertNull(KeptInBrowser::recoveryCodesToShow($this->browser, $session, $this->now->addSeconds(KeptInBrowser::RECOVERY_CODES_SECONDS)), 'Run out.');
    }

    public function test_codes_shown_are_drawn_once_more_with_the_same_done_only_for_a_press_again_within_its_seconds(): void
    {
        $session = $this->session('AAAAAAAAAAAAAAAAAAAAAA');

        $this->assertFalse(KeptInBrowser::recoveryCodesPressedAgain($this->browser, $session, $this->now));
        KeptInBrowser::keepRecoveryCodes($this->browser, $session, ['aaaaa-bbbbb-ccccc-ddddd'], true, $this->now);
        $this->assertTrue(KeptInBrowser::recoveryCodesPressedAgain($this->browser, $session, $this->now), 'Waiting to be shown.');
        $this->assertNotNull(KeptInBrowser::recoveryCodesToShow($this->browser, $session, $this->now));
        KeptInBrowser::shownRecoveryCodes($this->browser, '/oauth/authorize?state=sample', 'Said beside them.', $this->now);
        $this->assertNull(KeptInBrowser::recoveryCodesToShow($this->browser, $session, $this->now), 'Not drawn again without a press.');

        $this->assertTrue(KeptInBrowser::recoveryCodesPressedAgain($this->browser, $session, $this->now->addSeconds(SecondPress::SECONDS - 1)));
        $this->assertSame(['codes' => ['aaaaa-bbbbb-ccccc-ddddd'], 'firstSetUp' => true, 'done' => '/oauth/authorize?state=sample', 'status' => 'Said beside them.'], KeptInBrowser::recoveryCodesToShow($this->browser, $session, $this->now));
        $this->assertNull(KeptInBrowser::recoveryCodesToShow($this->browser, $session, $this->now), 'Drawn once more, not twice.');
        $this->assertFalse(KeptInBrowser::recoveryCodesPressedAgain($this->browser, $this->session('BBBBBBBBBBBBBBBBBBBBBB'), $this->now), 'Another sign-in session finds none.');
        KeptInBrowser::keepRecoveryCodes($this->browser, $session, ['aaaaa-bbbbb-ccccc-ddddd'], true, $this->now);
        KeptInBrowser::shownRecoveryCodes($this->browser, '/signIn/security/secondFactor', null, $this->now);
        $this->assertFalse(KeptInBrowser::recoveryCodesPressedAgain($this->browser, $session, $this->now->addSeconds(SecondPress::SECONDS)), 'Past the seconds they are gone.');
    }

    public function test_the_way_on_from_a_sign_in_waits_for_its_session_and_time_and_is_taken_once(): void
    {
        $session = $this->session('AAAAAAAAAAAAAAAAAAAAAA');
        SetUpReturn::keep($this->browser, $session, '/oauth/authorize?state=sample', $this->now);

        SetUpReturn::keepOn($this->browser, $session, $this->now->addSeconds(SetUpReturn::LIFE_SECONDS - 1));
        $this->assertNull(SetUpReturn::take($this->browser, $this->session('BBBBBBBBBBBBBBBBBBBBBB'), $this->now), 'Another sign-in session.');
        SetUpReturn::keep($this->browser, $session, '/oauth/authorize?state=sample', $this->now);
        SetUpReturn::keepOn($this->browser, $session, $this->now->addSeconds(SetUpReturn::LIFE_SECONDS - 1));
        $this->assertSame('/oauth/authorize?state=sample', SetUpReturn::take($this->browser, $session, $this->now->addSeconds(2 * SetUpReturn::LIFE_SECONDS - 2)), 'Its time started again.');
        $this->assertNull(SetUpReturn::take($this->browser, $session, $this->now), 'Taken once.');
        SetUpReturn::keep($this->browser, $session, '/oauth/authorize?state=sample', $this->now);
        SetUpReturn::keepOn($this->browser, $session, $this->now->addSeconds(SetUpReturn::LIFE_SECONDS));
        $this->assertNull(SetUpReturn::take($this->browser, $session, $this->now->addSeconds(SetUpReturn::LIFE_SECONDS)), 'Run out, it is not kept on.');
        SetUpReturn::keep($this->browser, $session, '/oauth/authorize?state=sample', $this->now);
        SetUpReturn::forget($this->browser);
        $this->assertNull(SetUpReturn::take($this->browser, $session, $this->now));
    }

    public function test_a_removal_is_recalled_for_its_own_factor_and_session_within_its_seconds(): void
    {
        $session = $this->session('AAAAAAAAAAAAAAAAAAAAAA');
        RemovedFactor::note($this->browser, $session, 'factorOne', 'It is removed.', $this->now);

        $this->assertSame('It is removed.', RemovedFactor::recall($this->browser, $session, 'factorOne', $this->now->addSeconds(SecondPress::SECONDS - 1)));
        $this->assertNull(RemovedFactor::recall($this->browser, $session, 'factorTwo', $this->now), 'Another factor.');
        $this->assertNull(RemovedFactor::recall($this->browser, $this->session('BBBBBBBBBBBBBBBBBBBBBB'), 'factorOne', $this->now), 'Another sign-in session.');
        $this->assertNull(RemovedFactor::recall($this->browser, $session, 'factorOne', $this->now->addSeconds(SecondPress::SECONDS)), 'Past the seconds.');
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
