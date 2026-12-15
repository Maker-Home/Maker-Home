<?php

declare(strict_types=1);

namespace Tests\Feature\SecondFactorPages;

/**
 * The shape of the step after the first factor on the server's pages (docs/design.md SEC-2): "Verify it's
 * you", the passkey first where there is one, the one code field, and under them Use a recovery code and
 * Lost your second factor?, each of which opens its form in place at the page's fragment, with no script
 * and no page load; a wrong recovery code comes back to the page with its form open.
 */
final class StepPageWaysTest extends SecondFactorPagesTestCase
{
    public function test_the_code_comes_first_and_the_recovery_code_and_the_lost_factor_open_in_place_at_their_fragments(): void
    {
        $made = $this->withAuthenticator();
        $this->signInWithPassword($this->addressOf($made['person']));

        $page = $this->browse('GET', '/signIn/secondFactor');

        $page->assertStatus(200)->assertSee('Verify it&#039;s you', false)->assertSee('Finish signing in with your second factor.');
        $page->assertSee('<input id="second-factor-code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" autofocus required maxlength="64">', false);
        $page->assertSeeInOrder(['Code from your authenticator app', 'Continue', 'href="#recoveryCode"', 'Use a recovery code', 'href="#lost"', 'Lost your second factor?'], false);
        $page->assertSeeInOrder(['id="recoveryCode"', 'Use one of the recovery codes you were given when you set up your second factor. Each works once.', 'Recovery code', 'href="#code"', 'Back to the code', 'href="#lostAfterRecovery"', 'Lost your second factor?'], false);
        $page->assertSeeInOrder(['id="lost"', 'id="lostAfterRecovery"', 'Use one of your recovery codes if you have them. If you have none, ask an admin of the organization to reset your second factor.', 'Start again'], false);
        $this->assertStringNotContainsString('<script', (string) $page->getContent(), 'The swaps need no script.');
        $css = (string) file_get_contents(public_path('assets/signIn.css'));
        $this->assertStringContainsString('.mh-step:has(#recoveryCode:target, #lostAfterRecovery:target) .mh-step-recovery', $css);
        $this->assertStringContainsString('.mh-step:has(#lost:target, #lostAfterRecovery:target) .mh-step-lost', $css);
    }

    public function test_a_wrong_recovery_code_comes_back_with_its_form_open(): void
    {
        $made = $this->withAuthenticator();
        $this->signInWithPassword($this->addressOf($made['person']));
        $this->browse('GET', '/signIn/secondFactor');

        $wrong = $this->browse('POST', '/signIn/secondFactor/recoveryCode', ['code' => 'not-a-recovery-code']);

        $wrong->assertStatus(303);
        $this->assertStringEndsWith('/signIn/secondFactor#recoveryCode', (string) $wrong->headers->get('Location'));
        $this->assertSame([], $this->sessionsOf($made['person']));
    }

    public function test_a_wrong_code_comes_back_with_the_code_open(): void
    {
        $made = $this->withAuthenticator();
        $this->signInWithPassword($this->addressOf($made['person']));
        $this->browse('GET', '/signIn/secondFactor');

        $wrong = $this->browse('POST', '/signIn/secondFactor/code', ['code' => $this->wrongCode($made['secret'])]);

        $this->assertStringEndsWith('/signIn/secondFactor', (string) $wrong->headers->get('Location'));
    }

    public function test_a_person_with_a_passkey_and_no_app_sees_the_passkey_and_the_two_links_alone(): void
    {
        $made = $this->withPasskey();
        $this->signInWithPassword($this->addressOf($made['person']));

        $page = $this->browse('GET', '/signIn/secondFactor');

        $page->assertStatus(200)->assertSeeInOrder(['Use your passkey', 'Use a recovery code', 'Lost your second factor?']);
        $page->assertDontSee('Code from your authenticator app')->assertDontSee('mh-sign-in-or', false);
    }
}
