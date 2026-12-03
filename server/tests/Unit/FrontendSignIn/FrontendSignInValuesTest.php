<?php

declare(strict_types=1);

namespace Tests\Unit\FrontendSignIn;

use App\Enums\FrontendSignIn\AuthenticationWay;
use App\Enums\FrontendSignIn\FrontendLinkType;
use App\Enums\FrontendSignIn\FrontendSignInState;
use App\Enums\FrontendSignIn\SecondFactorAgainState;
use App\Enums\FrontendSignIn\SecondFactorStepType;
use App\Support\Contract\SecretInput;
use PHPUnit\Framework\TestCase;

/**
 * The values a first-party frontend's sign-in sends and is answered with (docs/design.md API-13, SEC-2,
 * SEC-59), written by hand: each enum holds these values and no other, and each value says what it means,
 * since the contract writes a value's meaning from its doc comment.
 */
final class FrontendSignInValuesTest extends TestCase
{
    /** @var array<class-string<\BackedEnum>, list<string>> */
    private const array VALUES = [
        FrontendSignInState::class => ['signedIn', 'secondFactorNeeded', 'newPasswordNeeded'],
        SecondFactorAgainState::class => ['ask', 'setUpDue'],
        AuthenticationWay::class => ['password', 'emailedLink', 'authenticatorCode', 'recoveryCode', 'passkeyOrSecurityKey'],
        FrontendLinkType::class => ['signIn', 'passwordReset', 'setUp', 'signInAddress', 'undoSignInAddress', 'messageAddress'],
        SecondFactorStepType::class => ['signIn', 'link'],
    ];

    public function test_each_enum_holds_the_values_written_here_and_each_says_what_it_means(): void
    {
        foreach (self::VALUES as $enum => $values) {
            $this->assertSame($values, array_map(static fn (\BackedEnum $case): string => (string) $case->value, $enum::cases()), $enum);
            foreach ((new \ReflectionEnum($enum))->getCases() as $case) {
                $this->assertNotFalse($case->getDocComment(), $enum.'::'.$case->getName());
            }
        }
    }

    public function test_a_secret_input_is_declared_on_the_form_request_once_for_each_field(): void
    {
        $attribute = (new \ReflectionClass(SecretInput::class))->getAttributes(\Attribute::class)[0]->newInstance();

        $this->assertSame(\Attribute::TARGET_CLASS | \Attribute::IS_REPEATABLE, $attribute->flags);
        $this->assertSame('password', (new SecretInput('password'))->field);
    }
}
