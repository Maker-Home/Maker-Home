<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Contracts\SignIn\FreshProofs;
use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\FreshProof as FreshProofAsked;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\EnvironmentName;
use App\Enums\SecondFactor\SecondFactorKind;
use App\Enums\SignIn\SignInFactor;
use App\Http\Middleware\CheckFreshProof;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\RateLimit;
use App\Models\SignIn\FreshProof;
use App\Services\SignIn\SignInSessionService;
use App\Services\SignInPages\Passwords;
use App\Services\SignInPages\ProofGiving;
use App\Support\Api\OperationDeclarations;
use App\Support\Database\RuntimeEnvironment;
use App\Support\Refusal;
use App\Support\SecondFactorPages\SecondFactorPagesAddresses;
use App\Support\SignIn\CurrentAccessToken;
use App\Support\SignInPages\ProofOutcome;
use App\Support\SignInPages\SampleAdmin;
use App\Support\SignInPages\SignInPagesNotices;
use Carbon\CarbonImmutable;
use Database\Fixtures\SampleAdminFixture;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Feature\SecondFactorPages\FlowsTestCase;
use Tests\Support\SignInPages\Operations\ChangeOwnPassword;

/**
 * Giving a fresh proof, the one flow of the server's proof pages and of a first-party frontend's
 * operations (docs/design.md SEC-59, API-13, D199). The pages' own tests hold the pages' path unchanged;
 * these hold what the pages never reach: a proof asked with no address to come back to, given only on a
 * call through a first-party frontend, by password, by a second factor and by an emailed link, with the
 * password in use beside the factor for a change that asks it, and the development sign-in recorded
 * again for the sample admin's proof by password there.
 */
final class ProofGivingTest extends FlowsTestCase
{
    public function test_a_proof_asked_with_no_return_address_keeps_neither_and_the_servers_pages_answer_it_as_a_link_that_does_not_work(): void
    {
        $signedIn = $this->browserSignedIn();

        $proof = $this->askedWithNoAddress($signedIn['session']);

        $this->assertNull($proof->return_address);
        $this->assertNull($proof->state);
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('GET', '/signIn/freshProof/'.$proof->public_id)));
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('POST', '/signIn/freshProof/'.$proof->public_id.'/password', ['password' => self::PASSWORD])));
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('POST', '/signIn/freshProof/'.$proof->public_id.'/link')));
        $this->assertSame([], $this->notifier->sent, 'No link is sent for it from the pages.');
        $this->assertNull($this->proofNow($proof)->given_at);
    }

    public function test_a_proof_is_asked_with_a_return_address_and_a_state_or_with_neither(): void
    {
        $signedIn = $this->browserSignedIn();
        $now = CarbonImmutable::now();
        $token = new CurrentAccessToken('a-token-of-the-test', null, [TokenScope::Everything], $now, $now->addHour(), $signedIn['session']);

        $this->expectException(\LogicException::class);
        $this->app->make(FreshProofs::class)->request($token, 'registerClient', [], null, 'state-of-the-sample-client');
    }

    public function test_through_a_first_party_frontend_the_password_gives_the_proof_and_the_browser_session_a_new_id(): void
    {
        $signedIn = $this->browserSignedIn();
        $proof = $this->askedWithNoAddress($signedIn['session']);
        $before = $this->cookie;

        $given = $this->firstParty(fn (Request $request): ProofOutcome => $this->giving()->byPassword($request, $proof->public_id, self::PASSWORD));

        $this->assertTrue($given->isGiven());
        $this->assertNull($given->next, 'A proof asked with no address goes back nowhere.');
        $this->assertSame(SignInFactor::Password, $this->proofNow($proof)->given_with);
        $this->assertNotSame($before, $this->cookie, 'The browser session has a new id.');
    }

    public function test_through_a_first_party_frontend_a_wrong_password_is_refused_naming_its_field_and_gives_nothing(): void
    {
        $signedIn = $this->browserSignedIn();
        $proof = $this->askedWithNoAddress($signedIn['session']);
        $before = $this->cookie;

        $refused = $this->firstParty(fn (Request $request): ProofOutcome => $this->giving()->byPassword($request, $proof->public_id, 'not the password at all'));

        $this->assertInstanceOf(Refusal::class, $refused->answer);
        $this->assertSame(RefusalCode::Malformed, $refused->answer->code);
        $this->assertSame(['password' => 'That is not your password.'], $refused->answer->fields);
        $this->assertTrue($refused->back);
        $this->assertNull($this->proofNow($proof)->given_at);
        $this->assertSame($before, $this->cookie, 'The browser session keeps its id.');
    }

    public function test_a_browser_not_signed_in_to_the_proofs_session_is_told_to_sign_in_again_and_an_unknown_proof_is_not_found(): void
    {
        $signedIn = $this->browserSignedIn();
        $proof = $this->askedWithNoAddress($signedIn['session']);
        $this->cookie = null;

        $elsewhere = $this->firstParty(fn (Request $request): ProofOutcome => $this->giving()->byPassword($request, $proof->public_id, self::PASSWORD));
        $unknown = $this->firstParty(fn (Request $request): ProofOutcome => $this->giving()->waiting($request, 'Nev3rAsked00000000000a'));

        $this->assertInstanceOf(Refusal::class, $elsewhere->answer);
        $this->assertSame(RefusalCode::SignInNeeded, $elsewhere->answer->code);
        $this->assertSame('/signIn/linkNotWorking', $elsewhere->next, 'With no address to go back to, the pages would say it does not work.');
        $this->assertInstanceOf(Refusal::class, $unknown->answer);
        $this->assertSame(RefusalCode::NotFound, $unknown->answer->code);
        $this->assertNull($this->proofNow($proof)->given_at);
    }

    public function test_through_a_first_party_frontend_a_second_factor_gives_the_proof_and_a_second_press_is_the_same_answer(): void
    {
        $made = $this->withAuthenticator();
        $session = $this->signInWithCode($made);
        $proof = $this->askedWithNoAddress($session);
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('GET', SecondFactorPagesAddresses::PROOF_STEP.$proof->public_id)), 'The server\'s step does not give it.');
        $code = $this->nextCode($made['secret']);
        $before = $this->cookie;

        $given = $this->firstParty(fn (Request $request): ProofOutcome => $this->giving()->bySecondFactor($request, $proof->public_id, SecondFactorKind::AuthenticatorCode, $code, null));
        $givenAt = $this->proofNow($proof)->given_at;
        $again = $this->firstParty(fn (Request $request): ProofOutcome => $this->giving()->bySecondFactor($request, $proof->public_id, SecondFactorKind::AuthenticatorCode, $code, null));

        $this->assertTrue($given->isGiven());
        $this->assertNull($given->next);
        $this->assertSame(SignInFactor::AuthenticatorCode, $this->proofNow($proof)->given_with);
        $this->assertSame($before, $this->cookie, 'A proof given with a second factor keeps the session\'s id.');
        $this->assertTrue($again->isGiven(), 'The code, used by the first press, is not checked again.');
        $this->assertEquals($givenAt, $this->proofNow($proof)->given_at);
    }

    public function test_a_person_with_a_second_factor_is_given_no_proof_by_password_and_sent_no_link(): void
    {
        $made = $this->withAuthenticator();
        $session = $this->signInWithCode($made);
        $proof = $this->askedWithNoAddress($session);

        $byPassword = $this->firstParty(fn (Request $request): ProofOutcome => $this->giving()->byPassword($request, $proof->public_id, self::PASSWORD));
        $link = $this->firstParty(fn (Request $request): ProofOutcome => $this->giving()->sendLink($request, $proof->public_id));

        foreach ([$byPassword, $link] as $refused) {
            $this->assertInstanceOf(Refusal::class, $refused->answer);
            $this->assertSame(RefusalCode::SecondFactorNeeded, $refused->answer->code);
            $this->assertSame(SecondFactorPagesAddresses::PROOF_STEP.$proof->public_id, $refused->next);
        }
        $this->assertSame([], $this->notifier->sent);
        $this->assertNull($this->proofNow($proof)->given_at);
    }

    public function test_a_proof_for_changing_the_own_password_also_asks_the_password_in_use_beside_the_second_factor(): void
    {
        $this->registerChangeOwnPassword();
        $made = $this->withAuthenticator();
        $session = $this->signInWithCode($made);
        $proof = $this->askedWithNoAddress($session, 'changeOwnPassword');
        $wrongCode = $this->wrongCode($made['secret']);

        $none = $this->firstParty(fn (Request $request): ProofOutcome => $this->giving()->bySecondFactor($request, $proof->public_id, SecondFactorKind::AuthenticatorCode, $wrongCode, null));
        $wrong = $this->firstParty(fn (Request $request): ProofOutcome => $this->giving()->bySecondFactor($request, $proof->public_id, SecondFactorKind::AuthenticatorCode, $wrongCode, null, 'not the password at all'));
        $code = $this->nextCode($made['secret']);
        $given = $this->firstParty(fn (Request $request): ProofOutcome => $this->giving()->bySecondFactor($request, $proof->public_id, SecondFactorKind::AuthenticatorCode, $code, null, self::PASSWORD));

        $this->assertTrue($this->giving()->asksPasswordInUse($proof));
        foreach (['none sent' => $none, 'a wrong one' => $wrong] as $case => $refused) {
            $this->assertInstanceOf(Refusal::class, $refused->answer, $case);
            $this->assertSame(RefusalCode::Malformed, $refused->answer->code, $case);
            $this->assertSame([ProofGiving::PASSWORD_IN_USE_FIELD], array_keys($refused->answer->fields), $case.': the password in use is judged before the code.');
        }
        $this->assertTrue($given->isGiven());
        $this->assertSame(SignInFactor::AuthenticatorCode, $this->proofNow($proof)->given_with);
    }

    public function test_the_password_in_use_is_asked_only_for_the_changes_that_ask_it_and_of_a_person_who_has_one(): void
    {
        $this->registerChangeOwnPassword();
        $signedIn = $this->browserSignedIn();
        $other = $this->askedWithNoAddress($signedIn['session']);
        $change = $this->askedWithNoAddress($signedIn['session'], 'changeOwnPassword');
        $this->assertFalse($this->giving()->asksPasswordInUse($other));
        $this->assertTrue($this->giving()->asksPasswordInUse($change));

        DB::transaction(function () use ($signedIn): void {
            $this->app->make(Passwords::class)->forget($signedIn['person']);
        });

        $this->assertFalse($this->giving()->asksPasswordInUse($change));
    }

    public function test_through_a_first_party_frontend_an_emailed_link_opened_and_pressed_gives_the_proof(): void
    {
        $signedIn = $this->browserSignedIn();
        $proof = $this->askedWithNoAddress($signedIn['session']);

        $sent = $this->firstParty(fn (Request $request): ProofOutcome => $this->giving()->sendLink($request, $proof->public_id));
        $secret = self::secretOf($this->linkSentTo(SignInPagesNotices::FRESH_PROOF_LINK, $this->addressOf($signedIn['person'])));
        $opened = $this->firstParty(fn (Request $request): ProofOutcome => $this->giving()->openLink($request, $secret));
        $openedGaveNothing = $this->proofNow($proof)->given_at === null;
        $given = $this->firstParty(fn (Request $request): ProofOutcome => $this->giving()->byLink($request));
        $used = $this->firstParty(fn (Request $request): ProofOutcome => $this->giving()->openLink($request, $secret));

        $this->assertInstanceOf(FreshProof::class, $sent->answer);
        $this->assertFalse($sent->isGiven());
        $this->assertInstanceOf(FreshProof::class, $opened->answer);
        $this->assertTrue($openedGaveNothing, 'Opening the link gives nothing.');
        $this->assertTrue($given->isGiven());
        $this->assertNull($given->next);
        $this->assertSame(SignInFactor::EmailedLink, $this->proofNow($proof)->given_with);
        $this->assertInstanceOf(Refusal::class, $used->answer);
        $this->assertSame(RefusalCode::LinkNotWorking, $used->answer->code);
    }

    public function test_on_a_developers_machine_the_sample_admins_proof_by_password_through_a_frontend_records_the_development_sign_in_again_and_on_the_pages_it_does_not(): void
    {
        $admin = $this->app->make(SampleAdminFixture::class)->sampleAdmin();
        try {
            $this->inEnvironment(EnvironmentName::Local);
            $this->signInWithPassword(SampleAdmin::SHORT_NAME, SampleAdmin::PASSWORD);
            $sessions = $this->sessionsOf($admin);
            $session = $sessions[count($sessions) - 1];
            $signedInAt = $this->stored($session)->provenAt(SignInFactor::DevelopmentSignIn);
            $this->assertNotNull($signedInAt);

            $this->travel(60)->seconds();
            $onThePages = $this->proofAskedFor($this->browserToken($session));
            $this->browse('POST', '/signIn/freshProof/'.$onThePages.'/password', ['password' => SampleAdmin::PASSWORD]);
            $afterThePages = $this->stored($session)->provenAt(SignInFactor::DevelopmentSignIn);
            $this->travel(60)->seconds();
            $proof = $this->askedWithNoAddress($session);
            $given = $this->firstParty(fn (Request $request): ProofOutcome => $this->giving()->byPassword($request, $proof->public_id, SampleAdmin::PASSWORD));

            $this->assertNotNull((new FreshProof)->newQuery()->where('public_id', $onThePages)->firstOrFail()->given_at, 'The pages gave theirs.');
            $this->assertEquals($signedInAt, $afterThePages, 'The pages leave the development sign-in as it was.');
            $this->assertTrue($given->isGiven());
            $renewed = $this->stored($session)->provenAt(SignInFactor::DevelopmentSignIn);
            $this->assertNotNull($renewed);
            $this->assertTrue($renewed->greaterThan($signedInAt), 'Recorded again with the proof.');
        } finally {
            $this->endSessionsOf($admin);
        }
    }

    /**
     * The flow, made as a request makes it.
     */
    private function giving(): ProofGiving
    {
        return $this->app->make(ProofGiving::class);
    }

    /**
     * Register a stand-in for the operation that changes a person's own password, asking a proof each
     * time, so a proof can be asked for it.
     */
    private function registerChangeOwnPassword(): void
    {
        Route::prefix('api/v1')->middleware(OperationDeclarations::GROUP)->group(static function (): void {
            Route::post('/sampleOwnPasswords', ChangeOwnPassword::class)->middleware([
                CheckPermission::using(Permission::MembersPersonUpdate),
                RateLimit::using(RateLimitClass::SignedInMember),
                CheckFreshProof::using(FreshProofAsked::Each),
                CheckScope::using(TokenScope::Everything),
            ]);
        });
    }

    /**
     * Run as if on a machine of another kind, the services that hold the environment made afresh.
     *
     * @param  EnvironmentName  $name  The kind of machine.
     */
    private function inEnvironment(EnvironmentName $name): void
    {
        $this->app->instance(RuntimeEnvironment::class, new RuntimeEnvironment($name));
        foreach ([SignInSessionService::class, SignInSessions::class] as $holds) {
            $this->app->forgetInstance($holds);
        }
    }
}
