<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Contracts\SignIn\ReauthenticationRepository;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\EnvironmentName;
use App\Enums\SecondFactor\SecondFactorType;
use App\Enums\SignIn\SignInFactor;
use App\Models\SignIn\Reauthentication;
use App\Services\SignIn\SignInSessionService;
use App\Services\SignInPages\Passwords;
use App\Services\SignInPages\Reauthenticating;
use App\Support\Database\RuntimeEnvironment;
use App\Support\Refusal;
use App\Support\SecondFactorPages\SecondFactorPagesAddresses;
use App\Support\SignIn\CurrentAccessToken;
use App\Support\SignInPages\ReauthenticationOutcome;
use App\Support\SignInPages\SampleAdmin;
use App\Support\SignInPages\SignInPagesNotices;
use Carbon\CarbonImmutable;
use Database\Fixtures\SampleAdminFixture;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Feature\SecondFactorPages\FlowsTestCase;

/**
 * Giving a reauthentication, the one flow of the server's reauthentication pages and of a first-party frontend's
 * operations (docs/design.md SEC-59, API-13, D199). The pages' own tests hold the pages' path unchanged;
 * these hold what the pages never reach: a reauthentication asked with no address to come back to, given only on a
 * call through a first-party frontend, by password, by a second factor and by an emailed link, with the
 * password in use beside the factor for a change that asks it, and the development sign-in recorded
 * again for the sample admin's reauthentication by password there.
 */
final class ReauthenticatingTest extends FlowsTestCase
{
    public function test_a_reauthentication_asked_with_no_return_address_keeps_neither_and_the_servers_pages_answer_it_as_a_link_that_does_not_work(): void
    {
        $signedIn = $this->browserSignedIn();

        $reauthentication = $this->askedWithNoUrl($signedIn['session']);

        $this->assertNull($reauthentication->return_address);
        $this->assertNull($reauthentication->state);
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('GET', '/signIn/reauthentication/'.$reauthentication->public_id)));
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('POST', '/signIn/reauthentication/'.$reauthentication->public_id.'/password', ['password' => self::PASSWORD])));
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('POST', '/signIn/reauthentication/'.$reauthentication->public_id.'/link')));
        $this->assertSame([], $this->notifier->sent, 'No link is sent for it from the pages.');
        $this->assertNull($this->reauthenticationNow($reauthentication)->given_at);
    }

    public function test_a_reauthentication_is_asked_with_a_return_address_and_a_state_or_with_neither(): void
    {
        $signedIn = $this->browserSignedIn();
        $now = CarbonImmutable::now();
        $token = new CurrentAccessToken('a-token-of-the-test', null, [TokenScope::Everything], $now, $now->addHour(), $signedIn['session']);

        $this->expectException(\LogicException::class);
        $this->app->make(ReauthenticationRepository::class)->request($token, 'registerClient', [], null, 'state-of-the-sample-client');
    }

    public function test_through_a_first_party_frontend_the_password_gives_the_reauthentication_and_keeps_the_browser_session_id(): void
    {
        $signedIn = $this->browserSignedIn();
        $reauthentication = $this->askedWithNoUrl($signedIn['session']);
        $before = $this->cookie;

        $given = $this->firstParty(fn (Request $request): ReauthenticationOutcome => $this->reauthenticating()->byPassword($request, $reauthentication->public_id, self::PASSWORD));

        $this->assertTrue($given->isGranted());
        $this->assertNull($given->next, 'A reauthentication asked with no address goes back nowhere.');
        $this->assertSame(SignInFactor::Password, $this->reauthenticationNow($reauthentication)->given_with);
        $this->assertSame($before, $this->cookie, 'On a first-party call the browser session keeps its id: the handle beside the token opens nothing alone.');
    }

    public function test_through_a_first_party_frontend_a_wrong_password_is_refused_naming_its_field_and_gives_nothing(): void
    {
        $signedIn = $this->browserSignedIn();
        $reauthentication = $this->askedWithNoUrl($signedIn['session']);
        $before = $this->cookie;

        $refused = $this->firstParty(fn (Request $request): ReauthenticationOutcome => $this->reauthenticating()->byPassword($request, $reauthentication->public_id, 'not the password at all'));

        $this->assertInstanceOf(Refusal::class, $refused->result);
        $this->assertSame(RefusalCode::InvalidArgument, $refused->result->code);
        $this->assertSame(['password' => 'That is not your password.'], ApiTestCase::withoutTags($refused->result->fields));
        $this->assertTrue($refused->back);
        $this->assertNull($this->reauthenticationNow($reauthentication)->given_at);
        $this->assertSame($before, $this->cookie, 'The browser session keeps its id.');
    }

    public function test_a_browser_not_signed_in_to_the_reauthentications_session_is_told_to_sign_in_again_and_an_unknown_reauthentication_is_not_found(): void
    {
        $signedIn = $this->browserSignedIn();
        $reauthentication = $this->askedWithNoUrl($signedIn['session']);
        $this->cookie = null;

        $elsewhere = $this->firstParty(fn (Request $request): ReauthenticationOutcome => $this->reauthenticating()->byPassword($request, $reauthentication->public_id, self::PASSWORD));
        $unknown = $this->firstParty(fn (Request $request): ReauthenticationOutcome => $this->reauthenticating()->waiting($request, 'Nev3rAsked00000000000a'));

        $this->assertInstanceOf(Refusal::class, $elsewhere->result);
        $this->assertSame(RefusalCode::SignInNeeded, $elsewhere->result->code);
        $this->assertSame('/signIn/linkNotWorking', $elsewhere->next, 'With no address to go back to, the pages would say it does not work.');
        $this->assertInstanceOf(Refusal::class, $unknown->result);
        $this->assertSame(RefusalCode::NotFound, $unknown->result->code);
        $this->assertNull($this->reauthenticationNow($reauthentication)->given_at);
    }

    public function test_through_a_first_party_frontend_a_second_factor_gives_the_reauthentication_and_a_second_press_is_the_same_answer(): void
    {
        $made = $this->withAuthenticator();
        $session = $this->signInWithCode($made);
        $reauthentication = $this->askedWithNoUrl($session);
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('GET', SecondFactorPagesAddresses::REAUTHENTICATION_STEP.$reauthentication->public_id)), 'The server\'s step does not give it.');
        $code = $this->nextCode($made['secret']);
        $before = $this->cookie;

        $given = $this->firstParty(fn (Request $request): ReauthenticationOutcome => $this->reauthenticating()->bySecondFactor($request, $reauthentication->public_id, SecondFactorType::AuthenticatorCode, $code, null));
        $givenAt = $this->reauthenticationNow($reauthentication)->given_at;
        $again = $this->firstParty(fn (Request $request): ReauthenticationOutcome => $this->reauthenticating()->bySecondFactor($request, $reauthentication->public_id, SecondFactorType::AuthenticatorCode, $code, null));

        $this->assertTrue($given->isGranted());
        $this->assertNull($given->next);
        $this->assertSame(SignInFactor::AuthenticatorCode, $this->reauthenticationNow($reauthentication)->given_with);
        $this->assertSame($before, $this->cookie, 'A reauthentication given with a second factor keeps the session\'s id.');
        $this->assertTrue($again->isGranted(), 'The code, used by the first press, is not checked again.');
        $this->assertEquals($givenAt, $this->reauthenticationNow($reauthentication)->given_at);
    }

    public function test_a_person_with_a_second_factor_is_given_no_reauthentication_by_password_and_sent_no_link(): void
    {
        $made = $this->withAuthenticator();
        $session = $this->signInWithCode($made);
        $reauthentication = $this->askedWithNoUrl($session);

        $byPassword = $this->firstParty(fn (Request $request): ReauthenticationOutcome => $this->reauthenticating()->byPassword($request, $reauthentication->public_id, self::PASSWORD));
        $link = $this->firstParty(fn (Request $request): ReauthenticationOutcome => $this->reauthenticating()->sendLink($request, $reauthentication->public_id));

        foreach ([$byPassword, $link] as $refused) {
            $this->assertInstanceOf(Refusal::class, $refused->result);
            $this->assertSame(RefusalCode::SecondFactorNeeded, $refused->result->code);
            $this->assertSame(SecondFactorPagesAddresses::REAUTHENTICATION_STEP.$reauthentication->public_id, $refused->next);
        }
        $this->assertSame([], $this->notifier->sent);
        $this->assertNull($this->reauthenticationNow($reauthentication)->given_at);
    }

    public function test_a_reauthentication_for_changing_the_own_password_also_asks_the_password_in_use_beside_the_second_factor(): void
    {
        $made = $this->withAuthenticator();
        $session = $this->signInWithCode($made);
        $reauthentication = $this->askedWithNoUrl($session, 'changeOwnPassword', ['personId' => $made['person']->public_id]);
        $wrongCode = $this->wrongCode($made['secret']);

        $none = $this->firstParty(fn (Request $request): ReauthenticationOutcome => $this->reauthenticating()->bySecondFactor($request, $reauthentication->public_id, SecondFactorType::AuthenticatorCode, $wrongCode, null));
        $wrong = $this->firstParty(fn (Request $request): ReauthenticationOutcome => $this->reauthenticating()->bySecondFactor($request, $reauthentication->public_id, SecondFactorType::AuthenticatorCode, $wrongCode, null, 'not the password at all'));
        $code = $this->nextCode($made['secret']);
        $given = $this->firstParty(fn (Request $request): ReauthenticationOutcome => $this->reauthenticating()->bySecondFactor($request, $reauthentication->public_id, SecondFactorType::AuthenticatorCode, $code, null, self::PASSWORD));

        $this->assertTrue($this->reauthenticating()->asksPasswordInUse($reauthentication));
        foreach (['none sent' => $none, 'a wrong one' => $wrong] as $case => $refused) {
            $this->assertInstanceOf(Refusal::class, $refused->result, $case);
            $this->assertSame(RefusalCode::InvalidArgument, $refused->result->code, $case);
            $this->assertSame([Reauthenticating::PASSWORD_IN_USE_FIELD], array_keys($refused->result->fields), $case.': the password in use is judged before the code.');
        }
        $this->assertTrue($given->isGranted());
        $this->assertSame(SignInFactor::AuthenticatorCode, $this->reauthenticationNow($reauthentication)->given_with);
    }

    public function test_the_password_in_use_is_asked_only_for_the_changes_that_ask_it_and_of_a_person_who_has_one(): void
    {
        $signedIn = $this->browserSignedIn();
        $other = $this->askedWithNoUrl($signedIn['session']);
        $change = $this->askedWithNoUrl($signedIn['session'], 'changeOwnPassword', ['personId' => $signedIn['person']->public_id]);
        $this->assertFalse($this->reauthenticating()->asksPasswordInUse($other));
        $this->assertTrue($this->reauthenticating()->asksPasswordInUse($change));

        DB::transaction(function () use ($signedIn): void {
            $this->app->make(Passwords::class)->forget($signedIn['person']);
        });

        $this->assertFalse($this->reauthenticating()->asksPasswordInUse($change));
    }

    public function test_through_a_first_party_frontend_an_emailed_link_opened_and_pressed_gives_the_reauthentication(): void
    {
        $signedIn = $this->browserSignedIn();
        $reauthentication = $this->askedWithNoUrl($signedIn['session']);

        $sent = $this->firstParty(fn (Request $request): ReauthenticationOutcome => $this->reauthenticating()->sendLink($request, $reauthentication->public_id));
        $secret = self::secretOf($this->linkSentTo(SignInPagesNotices::REAUTHENTICATION_LINK, $this->addressOf($signedIn['person'])));
        $opened = $this->firstParty(fn (Request $request): ReauthenticationOutcome => $this->reauthenticating()->openLink($request, $secret));
        $openedGaveNothing = $this->reauthenticationNow($reauthentication)->given_at === null;
        $given = $this->firstParty(fn (Request $request): ReauthenticationOutcome => $this->reauthenticating()->byLink($request));
        $used = $this->firstParty(fn (Request $request): ReauthenticationOutcome => $this->reauthenticating()->openLink($request, $secret));

        $this->assertInstanceOf(Reauthentication::class, $sent->result);
        $this->assertFalse($sent->isGranted());
        $this->assertInstanceOf(Reauthentication::class, $opened->result);
        $this->assertTrue($openedGaveNothing, 'Opening the link gives nothing.');
        $this->assertTrue($given->isGranted());
        $this->assertNull($given->next);
        $this->assertSame(SignInFactor::EmailedLink, $this->reauthenticationNow($reauthentication)->given_with);
        $this->assertInstanceOf(Refusal::class, $used->result);
        $this->assertSame(RefusalCode::LinkNotWorking, $used->result->code);
    }

    public function test_on_a_developers_machine_the_sample_admins_reauthentication_by_password_through_a_frontend_records_the_development_sign_in_again_and_on_the_pages_it_does_not(): void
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
            $onThePages = $this->reauthenticationAskedFor($this->browserToken($session));
            $this->browse('POST', '/signIn/reauthentication/'.$onThePages.'/password', ['password' => SampleAdmin::PASSWORD]);
            $afterThePages = $this->stored($session)->provenAt(SignInFactor::DevelopmentSignIn);
            $this->travel(60)->seconds();
            $reauthentication = $this->askedWithNoUrl($session);
            $given = $this->firstParty(fn (Request $request): ReauthenticationOutcome => $this->reauthenticating()->byPassword($request, $reauthentication->public_id, SampleAdmin::PASSWORD));

            $this->assertNotNull((new Reauthentication)->newQuery()->where('public_id', $onThePages)->firstOrFail()->given_at, 'The pages gave theirs.');
            $this->assertEquals($signedInAt, $afterThePages, 'The pages leave the development sign-in as it was.');
            $this->assertTrue($given->isGranted());
            $renewed = $this->stored($session)->provenAt(SignInFactor::DevelopmentSignIn);
            $this->assertNotNull($renewed);
            $this->assertTrue($renewed->greaterThan($signedInAt), 'Recorded again with the reauthentication.');
        } finally {
            $this->endSessionsOf($admin);
        }
    }

    /**
     * The flow, made as a request makes it.
     */
    private function reauthenticating(): Reauthenticating
    {
        return $this->app->make(Reauthenticating::class);
    }

    /**
     * Run as if on a machine of another type, the services that hold the environment made afresh.
     *
     * @param  EnvironmentName  $name  The type of machine.
     */
    private function inEnvironment(EnvironmentName $name): void
    {
        $this->swap(RuntimeEnvironment::class, new RuntimeEnvironment($name));
        foreach ([SignInSessionService::class, SignInSessionRepository::class] as $holds) {
            $this->app->forgetInstance($holds);
        }
    }
}
