<?php

declare(strict_types=1);

namespace Tests\Unit\Support\SignIn;

use App\ApiClient\FrontendSignIn;
use App\Support\SignIn\LinkPaths;
use PHPUnit\Framework\TestCase;

final class LinkPathsTest extends TestCase
{
    public function test_each_state_of_a_step_leads_to_its_page(): void
    {
        $this->assertSame('/signIn/finish', LinkPaths::after(FrontendSignIn::fromArray(['state' => 'signedIn'])));
        $this->assertSame('/signIn/secondFactor?step=link', LinkPaths::after(FrontendSignIn::fromArray(['state' => 'secondFactorNeeded'])));
        $this->assertSame('/signIn/newPassword', LinkPaths::after(FrontendSignIn::fromArray(['state' => 'newPasswordNeeded'])));
    }

    public function test_a_state_a_newer_server_sends_leads_back_to_the_sign_in_form(): void
    {
        $this->assertSame('/signIn', LinkPaths::after(FrontendSignIn::fromArray(['state' => 'aStateAddedLater'])));
    }
}
