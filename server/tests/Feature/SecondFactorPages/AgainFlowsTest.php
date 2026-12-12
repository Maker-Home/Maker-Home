<?php

declare(strict_types=1);

namespace Tests\Feature\SecondFactorPages;

use App\Contracts\Permissions\SystemAdmins;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\EnvironmentName;
use App\Enums\FrontendSignIn\AuthenticationWay;
use App\Enums\FrontendSignIn\SecondFactorAgainState;
use App\Enums\SecondFactor\SecondFactorType;
use App\Enums\SignIn\SignInFactor;
use App\Services\SecondFactorPages\AgainFlows;
use App\Services\SignIn\SignInSessionService;
use App\Support\Database\RuntimeEnvironment;
use App\Support\SecondFactorPages\AgainOutcome;
use App\Support\SecondFactorPages\SecondFactorPagesAddresses;
use App\Support\SignInPages\SampleAdmin;
use Database\Fixtures\SampleAdminFixture;
use Illuminate\Http\Request;
use Tests\ApiTestCase;
use Tests\Support\Events\ClassTaught;

/**
 * The second factor given again, the one flow of the server's step page and of a first-party frontend's
 * operations (docs/design.md SEC-21, R127, D199). The page's own tests hold its path, where a client's
 * way back is the gate, unchanged; these hold the path with no way back: on a call through a first-party
 * frontend nothing gates the step but the sign-in, a role holder with no second factor is told a set-up
 * is due, and the sample admin of a developer's machine is asked the password alone.
 */
final class AgainFlowsTest extends FlowsTestCase
{
    public function test_through_a_first_party_frontend_the_factor_is_asked_and_given_with_no_way_back_and_a_second_press_is_the_same_answer(): void
    {
        $made = $this->withAuthenticator();
        $session = $this->signInWithCode($made);
        $before = $this->stored($session)->authenticator_code_proven_at;
        $this->assertNotNull($before);
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('GET', SecondFactorPagesAddresses::AGAIN)), 'The page asks nothing with no way back.');
        $this->travel(60)->seconds();
        $code = $this->nextCode($made['secret']);

        $begun = $this->firstParty(fn (Request $request): AgainOutcome => $this->flows()->begin($request));
        $given = $this->firstParty(fn (Request $request): AgainOutcome => $this->flows()->give($request, SecondFactorType::AuthenticatorCode, $code, null));
        $again = $this->firstParty(fn (Request $request): AgainOutcome => $this->flows()->give($request, SecondFactorType::AuthenticatorCode, $code, null));

        $this->assertSame(SecondFactorAgainState::Ask, $begun->state);
        $this->assertContains(AuthenticationWay::AuthenticatorCode, $begun->ways);
        $this->assertTrue($given->given);
        $this->assertNull($given->next, 'There is no way back to go to.');
        $proven = $this->stored($session)->authenticator_code_proven_at;
        $this->assertNotNull($proven);
        $this->assertTrue($proven->greaterThan($before), 'Recorded on the browser\'s sign-in session.');
        $this->assertTrue($again->given, 'The code, used by the first press, is not checked again.');
        $this->assertNull($again->refusal);
    }

    public function test_through_a_first_party_frontend_a_wrong_answer_is_refused_back_at_the_step(): void
    {
        $made = $this->withAuthenticator();
        $this->signInWithCode($made);
        $wrongCode = $this->wrongCode($made['secret']);

        $wrong = $this->firstParty(fn (Request $request): AgainOutcome => $this->flows()->give($request, SecondFactorType::AuthenticatorCode, $wrongCode, null));

        $this->assertFalse($wrong->given);
        $this->assertNotNull($wrong->refusal);
        $this->assertTrue($wrong->back);
        $this->assertSame(SecondFactorPagesAddresses::AGAIN, $wrong->next);
    }

    public function test_a_role_holder_with_no_second_factor_is_told_a_set_up_is_due_and_anyone_else_with_none_is_asked_nothing(): void
    {
        $signedIn = $this->browserSignedIn();

        $nothing = $this->firstParty(fn (Request $request): AgainOutcome => $this->flows()->begin($request));
        $this->app->make(SystemAdmins::class)->grant($signedIn['person']);
        $due = $this->firstParty(fn (Request $request): AgainOutcome => $this->flows()->begin($request));

        $this->assertNull($nothing->state);
        $this->assertFalse($nothing->given);
        $this->assertNull($nothing->refusal);
        $this->assertNull($nothing->next);
        $this->assertSame(SecondFactorAgainState::SetUpDue, $due->state);
        $this->assertSame(SecondFactorPagesAddresses::FACTORS, $due->next);
    }

    public function test_a_person_who_teaches_a_class_and_holds_no_role_with_no_second_factor_is_told_a_set_up_is_due(): void
    {
        $signedIn = $this->browserSignedIn();
        $this->app->make(ClassTaught::class)->by($signedIn['person']);

        $due = $this->firstParty(fn (Request $request): AgainOutcome => $this->flows()->begin($request));

        $this->assertSame(SecondFactorAgainState::SetUpDue, $due->state);
        $this->assertSame(SecondFactorPagesAddresses::FACTORS, $due->next);
    }

    public function test_a_browser_signed_in_to_nothing_is_told_to_sign_in_again(): void
    {
        $this->cookie = null;

        $begun = $this->firstParty(fn (Request $request): AgainOutcome => $this->flows()->begin($request));
        $given = $this->firstParty(fn (Request $request): AgainOutcome => $this->flows()->give($request, SecondFactorType::AuthenticatorCode, '123456', null));

        foreach ([$begun, $given] as $refused) {
            $this->assertSame(RefusalCode::SignInNeeded, $refused->refusal?->code);
            $this->assertFalse($refused->given);
        }
    }

    public function test_on_a_developers_machine_the_sample_admin_is_asked_the_password_alone_and_it_records_the_development_sign_in_again(): void
    {
        $admin = $this->app->make(SampleAdminFixture::class)->sampleAdmin();
        try {
            $this->swap(RuntimeEnvironment::class, new RuntimeEnvironment(EnvironmentName::Local));
            $this->app->forgetInstance(SignInSessionService::class);
            $this->app->forgetInstance(SignInSessionRepository::class);
            $this->signInWithPassword(SampleAdmin::SHORT_NAME, SampleAdmin::PASSWORD);
            $sessions = $this->sessionsOf($admin);
            $session = $sessions[count($sessions) - 1];
            $signedInAt = $this->stored($session)->provenAt(SignInFactor::DevelopmentSignIn);
            $this->assertNotNull($signedInAt);
            $this->travel(60)->seconds();

            $begun = $this->firstParty(fn (Request $request): AgainOutcome => $this->flows()->begin($request));
            $wrong = $this->firstParty(fn (Request $request): AgainOutcome => $this->flows()->byPassword($request, 'not the password at all'));
            $given = $this->firstParty(fn (Request $request): AgainOutcome => $this->flows()->byPassword($request, SampleAdmin::PASSWORD));

            $this->assertSame(SecondFactorAgainState::Ask, $begun->state);
            $this->assertSame([AuthenticationWay::Password], $begun->ways);
            $this->assertSame(RefusalCode::InvalidArgument, $wrong->refusal?->code);
            $this->assertSame(['password' => 'That is not your password.'], ApiTestCase::withoutTags($wrong->refusal->fields));
            $this->assertTrue($given->given);
            $renewed = $this->stored($session)->provenAt(SignInFactor::DevelopmentSignIn);
            $this->assertNotNull($renewed);
            $this->assertTrue($renewed->greaterThan($signedInAt));
        } finally {
            $this->endSessionsOf($admin);
        }
    }

    /**
     * The flow, made as a request makes it.
     */
    private function flows(): AgainFlows
    {
        return $this->app->make(AgainFlows::class);
    }
}
