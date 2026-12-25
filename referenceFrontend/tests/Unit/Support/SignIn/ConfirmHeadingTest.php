<?php

declare(strict_types=1);

namespace Tests\Unit\Support\SignIn;

use App\ApiClient\AuthenticationWay;
use App\Support\SignIn\ConfirmHeading;
use PHPUnit\Framework\TestCase;

/**
 * The confirm dialog's heading names the one main way offered beside the fallbacks, and reads "Confirm it is you" for
 * more than one or none.
 */
final class ConfirmHeadingTest extends TestCase
{
    public function test_the_heading_names_the_one_main_way_offered_beside_the_fallbacks(): void
    {
        $this->assertSame('Confirm your password', ConfirmHeading::for(['password']));
        $this->assertSame('Confirm your password', ConfirmHeading::for(['password', 'emailedLink']));
        $this->assertSame('Enter the code from your authenticator app', ConfirmHeading::for([AuthenticationWay::AuthenticatorCode, AuthenticationWay::RecoveryCode]));
        $this->assertSame('Use your passkey or security key', ConfirmHeading::for(['passkeyOrSecurityKey', 'recoveryCode']));
        $this->assertSame('Enter a recovery code', ConfirmHeading::for(['recoveryCode']));
    }

    public function test_more_than_one_main_way_or_none_reads_confirm_it_is_you(): void
    {
        $this->assertSame(ConfirmHeading::ANY_WAY, ConfirmHeading::for(['authenticatorCode', 'passkeyOrSecurityKey', 'recoveryCode']));
        $this->assertSame(ConfirmHeading::ANY_WAY, ConfirmHeading::for(['emailedLink']));
        $this->assertSame(ConfirmHeading::ANY_WAY, ConfirmHeading::for([]));
        $this->assertSame(ConfirmHeading::ANY_WAY, ConfirmHeading::for(['somethingNew']));
    }
}
