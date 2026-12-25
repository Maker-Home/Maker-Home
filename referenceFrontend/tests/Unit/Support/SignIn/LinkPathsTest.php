<?php

declare(strict_types=1);

namespace Tests\Unit\Support\SignIn;

use App\ApiClient\FrontendSignIn;
use App\Support\SignIn\LinkPaths;
use PHPUnit\Framework\TestCase;

/**
 * Each state of a sign-in link's step leads to its page, and a state a newer server sends leads back to the sign-in
 * form.
 */
final class LinkPathsTest extends TestCase
{
    public function test_each_state_of_a_step_leads_to_its_page(): void
    {
        $this->assertSame('/sign-in/finish', LinkPaths::after(FrontendSignIn::fromArray(['state' => 'signedIn'])));
        $this->assertSame('/sign-in/second-factor?step=link', LinkPaths::after(FrontendSignIn::fromArray(['state' => 'secondFactorNeeded'])));
        $this->assertSame('/sign-in/new-password', LinkPaths::after(FrontendSignIn::fromArray(['state' => 'newPasswordNeeded'])));
    }

    public function test_a_state_a_newer_server_sends_leads_back_to_the_sign_in_form(): void
    {
        $this->assertSame('/sign-in', LinkPaths::after(FrontendSignIn::fromArray(['state' => 'aStateAddedLater'])));
    }
}
