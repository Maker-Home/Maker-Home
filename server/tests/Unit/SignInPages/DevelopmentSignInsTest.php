<?php

declare(strict_types=1);

namespace Tests\Unit\SignInPages;

use App\Enums\EnvironmentName;
use App\Enums\SignIn\SignInFactor;
use App\Enums\SignIn\SignInSessionType;
use App\Models\SignIn\SignInSession;
use App\Services\SignInPages\DevelopmentSignIns;
use App\Support\Database\RuntimeEnvironment;
use App\Support\SignInPages\SampleAdmin;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/**
 * The one decider of the development sign-in (docs/design.md OPS-37): the second factor is stood in for
 * on a development machine and nowhere else, a test run and a real host included, and a session's
 * development sign-in counts only there and only for a browser's session.
 */
final class DevelopmentSignInsTest extends TestCase
{
    public function test_the_second_factor_is_stood_in_for_on_a_development_machine_alone(): void
    {
        foreach (EnvironmentName::cases() as $name) {
            $this->assertSame($name === EnvironmentName::Local, self::decider($name)->standsInForSecondFactor(), $name->value);
        }
    }

    public function test_a_browsers_development_sign_in_counts_on_a_development_machine_alone(): void
    {
        $at = CarbonImmutable::parse('2030-01-02 03:04:05', 'UTC');
        $session = self::session(SignInSessionType::Browser, $at);

        $this->assertTrue(self::decider(EnvironmentName::Local)->counts($session));
        $this->assertEquals($at, self::decider(EnvironmentName::Local)->provenAt($session));
        foreach ([EnvironmentName::Testing, EnvironmentName::Production] as $name) {
            $this->assertFalse(self::decider($name)->counts($session), $name->value);
            $this->assertNull(self::decider($name)->provenAt($session), $name->value);
        }
    }

    public function test_a_session_with_no_development_sign_in_or_of_another_type_counts_nothing(): void
    {
        $decider = self::decider(EnvironmentName::Local);

        $this->assertFalse($decider->counts(self::session(SignInSessionType::Browser, null)));
        $this->assertNull($decider->provenAt(self::session(SignInSessionType::Browser, null)));
        $this->assertFalse($decider->counts(self::session(SignInSessionType::PersonalToken, CarbonImmutable::parse('2030-01-02 03:04:05', 'UTC'))));
    }

    /**
     * The decider, as a process started in an environment makes it.
     *
     * @param  EnvironmentName  $name  The environment.
     */
    private static function decider(EnvironmentName $name): DevelopmentSignIns
    {
        return new DevelopmentSignIns(new SampleAdmin(new RuntimeEnvironment($name)));
    }

    /**
     * A session of a type, with its development sign-in recorded at a time or none.
     *
     * @param  SignInSessionType  $type  The session's type.
     * @param  ?CarbonImmutable  $developmentSignInAt  When the development sign-in was recorded; null for none.
     */
    private static function session(SignInSessionType $type, ?CarbonImmutable $developmentSignInAt): SignInSession
    {
        $session = new SignInSession;
        $session->setDateFormat('Y-m-d H:i:sP');
        $session->type = $type;
        $session->setAttribute(SignInFactor::DevelopmentSignIn->column(), $developmentSignInAt);

        return $session;
    }
}
