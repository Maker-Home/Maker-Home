<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Contracts\People\SecondFactorStates;
use App\Contracts\SignIn\SecondFactorStep;
use App\Enums\SignIn\SignInFactor;
use App\Models\SignIn\FreshProof;
use App\Services\SignInPages\Passwords;
use App\Services\SignInPages\SecondFactorNotYetChecked;
use App\Support\Refusal;
use App\Support\SignInPages\SignInInProgress;
use App\Support\SignInPages\SignInPagesNotices;
use Carbon\CarbonImmutable;
use Database\Fixtures\CallerFixture;
use Tests\Support\SignInPages\ChosenSecondFactors;

/**
 * The step after the first factor, while its stand-in is bound (docs/design.md SEC-2, SEC-59): a person
 * who has a second factor is never let through on one factor. Their password or emailed link signs
 * nobody in, gives no fresh proof and changes nothing on the security page; each sends the browser to the
 * page that says the step is not available yet, and finishing a sign-in or a proof is refused.
 */
final class SecondFactorStepTest extends SignInPagesTestCase
{
    private ChosenSecondFactors $secondFactors;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->secondFactors = new ChosenSecondFactors;
        $this->app->instance(SecondFactorStates::class, $this->secondFactors);
        $this->app->forgetInstance(SecondFactorStep::class);
    }

    public function test_the_stand_in_is_what_is_bound(): void
    {
        $this->assertInstanceOf(SecondFactorNotYetChecked::class, $this->app->make(SecondFactorStep::class));
    }

    public function test_a_person_with_a_second_factor_is_not_signed_in_by_a_password_or_a_link(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->secondFactors->give($person);

        $withPassword = $this->signInWithPassword($this->addressOf($person));
        $this->browse('POST', '/signIn/link', ['address' => $this->addressOf($person)]);
        $this->workQueue();
        $this->browse('GET', $this->linkSentTo(SignInPagesNotices::SIGN_IN_LINK, $this->addressOf($person)));
        $withLink = $this->browse('POST', '/signIn/emailedLink');

        $this->assertSame('/signIn/secondFactorUnavailable', $this->pathOf($withPassword));
        $this->assertSame('/signIn/secondFactorUnavailable', $this->pathOf($withLink));
        $this->follow($withLink)->assertStatus(200)->assertSee('cannot be checked here yet');
        $this->assertSame([], $this->openSessionsOf($person), 'Nobody was signed in.');
        $this->assertSame('/signIn', $this->pathOf($this->browse('GET', '/signIn/security')), 'The browser is not signed in.');
    }

    public function test_finishing_a_sign_in_or_a_proof_is_refused(): void
    {
        $person = $this->people->withSignIn();
        $this->secondFactors->give($person);
        $step = $this->app->make(SecondFactorStep::class);
        $signIn = new SignInInProgress($person->publicId(), SignInFactor::Password, CarbonImmutable::now());

        $finished = $step->finishSignIn($signIn, SignInFactor::AuthenticatorCode, CallerFixture::DEVICE, CallerFixture::ADDRESS);

        $this->assertInstanceOf(Refusal::class, $finished);
        $this->assertSame('unavailable', $finished->code->value);
        $this->assertSame([], $this->openSessionsOf($person));
        $this->assertSame('/signIn/secondFactorUnavailable', $step->forSignIn($signIn));
        $this->assertNull($step->forSignIn(new SignInInProgress($this->people->withSignIn()->publicId(), SignInFactor::Password, CarbonImmutable::now())), 'A person with none needs no step.');
    }

    public function test_a_person_with_a_second_factor_gives_no_fresh_proof_with_a_password(): void
    {
        $signedIn = $this->browserSignedIn();
        $this->secondFactors->give($signedIn['person']);
        $asked = $this->callOperation('POST', '/api/v1/freshProofRequests', [
            'operationId' => 'registerClient',
            'pathParameters' => (object) [],
            'returnAddress' => $signedIn['client']->redirect_uris[0],
            'state' => 'state-of-the-sample-client',
        ], $signedIn['headers']);
        $proofId = (string) $asked->json('id');

        $refused = $this->browse('POST', '/signIn/freshProof/'.$proofId.'/password', ['password' => self::PASSWORD]);

        $this->assertSame('/signIn/secondFactorUnavailable', $this->pathOf($refused));
        $proof = (new FreshProof)->newQuery()->where('public_id', $proofId)->firstOrFail();
        $this->assertNull($proof->given_at);
        $this->assertInstanceOf(Refusal::class, $this->app->make(SecondFactorStep::class)->finishProof($proof, SignInFactor::PasskeyOrSecurityKey));
        $this->assertNull((new FreshProof)->newQuery()->whereKey($proof->id)->firstOrFail()->given_at);
    }

    public function test_a_signed_in_person_who_has_since_set_up_a_second_factor_changes_nothing_on_the_security_page(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->signInWithPassword($this->addressOf($person));
        $this->secondFactors->give($person);

        $refused = $this->browse('POST', '/signIn/security/password', ['currentPassword' => self::PASSWORD, 'password' => 'another long enough password', 'passwordAgain' => 'another long enough password']);

        $this->assertSame('/signIn/secondFactorUnavailable', $this->pathOf($refused));
        $this->assertTrue($this->app->make(Passwords::class)->matches($person, self::PASSWORD));
    }
}
