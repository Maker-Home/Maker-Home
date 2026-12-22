<?php

declare(strict_types=1);

namespace Tests\Unit\Services\SignIn;

use App\ApiClient\FrontendSignInState;
use App\Services\SignIn\SecondFactorStepPage;
use App\Support\Api\ShownRefusal;
use PHPUnit\Framework\TestCase;

/**
 * Where the step's page sends a browser on, and what it answers with, from what the API answered alone
 * (App\Services\SignIn\SecondFactorStepPage); the page itself is drawn in
 * Tests\Feature\SignIn\SecondFactor\SecondFactorStepTest.
 */
final class SecondFactorStepPageTest extends TestCase
{
    public function test_a_signed_in_browser_goes_on_to_finish_and_a_links_step_to_the_new_password(): void
    {
        $this->assertSame('/sign-in/finish', SecondFactorStepPage::nextUrl(FrontendSignInState::SignedIn));
        $this->assertSame('/sign-in/new-password', SecondFactorStepPage::nextUrl(FrontendSignInState::NewPasswordNeeded));
    }

    public function test_a_step_that_waits_or_a_state_not_known_sends_nobody_on(): void
    {
        $this->assertNull(SecondFactorStepPage::nextUrl(FrontendSignInState::SecondFactorNeeded));
        $this->assertNull(SecondFactorStepPage::nextUrl('aStateOfANewerServer'));
    }

    public function test_a_redirect_is_one_a_reload_does_not_send_again_and_is_not_stored(): void
    {
        $sent = SecondFactorStepPage::sendOn('/sign-in/finish');

        $this->assertSame(303, $sent->getStatusCode());
        $this->assertSame('/sign-in/finish', $sent->getTargetUrl());
        $this->assertStringContainsString('no-store', (string) $sent->headers->get('Cache-Control'));
    }

    public function test_a_number_address_is_told_from_a_name(): void
    {
        $this->assertTrue(SecondFactorStepPage::isNumberAddress('192.0.2.20'));
        $this->assertTrue(SecondFactorStepPage::isNumberAddress('[::1]'));
        $this->assertFalse(SecondFactorStepPage::isNumberAddress('localhost'));
        $this->assertFalse(SecondFactorStepPage::isNumberAddress('members.example.org'));
    }

    public function test_a_refusals_page_answers_with_the_status_of_its_code(): void
    {
        $this->assertSame(422, SecondFactorStepPage::statusOf(new ShownRefusal('invalidArgument', 'Check it.')));
        $this->assertSame(403, SecondFactorStepPage::statusOf(new ShownRefusal('permissionMissing', 'Not this key.')));
        $this->assertSame(409, SecondFactorStepPage::statusOf(new ShownRefusal('signInRanOut', 'Start again.')));
        $this->assertSame(429, SecondFactorStepPage::statusOf(new ShownRefusal('overLimit', 'Wait.')));
        $this->assertSame(503, SecondFactorStepPage::statusOf(new ShownRefusal('aCodeOfANewerServer', 'Later.')));
    }
}
