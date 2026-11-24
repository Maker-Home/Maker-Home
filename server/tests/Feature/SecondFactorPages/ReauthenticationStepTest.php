<?php

declare(strict_types=1);

namespace Tests\Feature\SecondFactorPages;

use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\SignIn\SignInFactor;
use App\Models\People\Person;
use App\Models\SignIn\Client;
use App\Models\SignIn\Reauthentication;
use App\Models\SignIn\SignInSession;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use App\Support\SecondFactorPages\SecondPress;
use Database\Fixtures\CallerFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The second factor in a reauthentication (docs/design.md SEC-59, SEC-2): a person who has a second factor,
 * an admin or a member, gives the reauthentication with it and with nothing else. Their password and an emailed link
 * give none; the reauthentication's page sends them to the step, which says what is about to be done; a wrong answer
 * gives nothing; a right one gives the reauthentication on the session that asked and sends the browser back to the
 * client with its state.
 */
final class ReauthenticationStepTest extends SecondFactorPagesTestCase
{
    public function test_a_member_with_a_second_factor_gives_a_reauthentication_only_with_it(): void
    {
        $made = $this->withAuthenticator();
        [$session, $client, $headers] = $this->signedInWithToken($made);
        $reauthenticationId = $this->askForReauthentication($client->redirect_uris[0], $headers);

        $page = $this->browse('GET', '/signIn/reauthentication/'.$reauthenticationId);
        $byPassword = $this->browse('POST', '/signIn/reauthentication/'.$reauthenticationId.'/password', ['password' => self::PASSWORD]);
        $byLink = $this->browse('POST', '/signIn/reauthentication/'.$reauthenticationId.'/link');
        $this->assertSame('/signIn/secondFactor/reauthentication/'.$reauthenticationId, $this->pathOf($byLink), 'A link is no reauthentication for a person with a second factor.');
        $this->assertSame([], $this->notifier->sent, 'So none is sent, with its secret.');

        $this->assertSame('/signIn/secondFactor/reauthentication/'.$reauthenticationId, $this->pathOf($page), 'The reauthentication\'s page sends a person with a second factor on to the step.');
        $this->assertSame('/signIn/secondFactor/reauthentication/'.$reauthenticationId, $this->pathOf($byPassword));
        $this->assertNull($this->reauthentication($reauthenticationId)->given_at, 'A password gives no reauthentication.');
        $step = $this->browse('GET', '/signIn/secondFactor/reauthentication/'.$reauthenticationId);
        $step->assertStatus(200)->assertSee('Confirm it is you');
        $this->assertNotSame('', trim((string) $this->textOf($step, 'reauthentication-action')), 'The step says what is about to be done.');

        $wrong = $this->browse('POST', '/signIn/secondFactor/reauthentication/'.$reauthenticationId.'/code', ['code' => $this->wrongCode($made['secret'])]);
        $this->assertSame('/signIn/secondFactor/reauthentication/'.$reauthenticationId, $this->pathOf($wrong));
        $this->assertNull($this->reauthentication($reauthenticationId)->given_at);

        $given = $this->browse('POST', '/signIn/secondFactor/reauthentication/'.$reauthenticationId.'/code', ['code' => $this->nextCode($made['secret'])]);

        $location = (string) $given->headers->get('Location');
        $this->assertStringStartsWith($client->redirect_uris[0].'?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame('state-of-the-sample-client', $query['state'] ?? null);
        $reauthentication = $this->reauthentication($reauthenticationId);
        $this->assertNotNull($reauthentication->given_at);
        $this->assertSame($session->id, $reauthentication->sign_in_session_id);
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('GET', '/signIn/secondFactor/reauthentication/'.$reauthenticationId)), 'A reauthentication given once is given.');
    }

    public function test_an_admin_proves_with_their_second_factor_which_also_makes_their_role_live_again(): void
    {
        $made = $this->withAuthenticator();
        $this->giveRole($made['person']);
        [$session, $client, $headers] = $this->signedInWithToken($made);
        $this->travel(2)->minutes();
        $reauthenticationId = $this->askForReauthentication($client->redirect_uris[0], $headers);

        $this->browse('POST', '/signIn/secondFactor/reauthentication/'.$reauthenticationId.'/recoveryCode', ['code' => $made['recoveryCodes'][2]]);

        $this->assertNotNull($this->reauthentication($reauthenticationId)->given_at);
        $stored = (new SignInSession)->newQuery()->whereKey($session->id)->firstOrFail();
        $before = $session->authenticator_code_proven_at;
        $this->assertNotNull($before);
        $this->assertTrue($stored->authenticator_code_proven_at?->greaterThan($before) ?? false, 'The factor is proven again on the session.');
        $this->assertSame(9, $this->factors->unusedRecoveryCodes($made['person']));
    }

    public function test_a_reauthentication_cannot_be_given_from_another_browser_which_is_sent_back_to_the_client_to_sign_in(): void
    {
        $made = $this->withAuthenticator();
        [, $client, $headers] = $this->signedInWithToken($made);
        $reauthenticationId = $this->askForReauthentication($client->redirect_uris[0], $headers);
        $this->cookie = null;
        $back = '/signedIn?'.http_build_query(['state' => 'state-of-the-sample-client', 'error' => 'signInNeeded']);

        $this->assertSame($back, $this->pathOf($this->browse('GET', '/signIn/secondFactor/reauthentication/'.$reauthenticationId)));
        $this->assertSame($back, $this->pathOf($this->browse('POST', '/signIn/secondFactor/reauthentication/'.$reauthenticationId.'/code', ['code' => $this->nextCode($made['secret'])])));
        $this->assertNull($this->reauthentication($reauthenticationId)->given_at);
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('GET', '/signIn/secondFactor/reauthentication/'.str_repeat('A', 22))), 'A reauthentication that is not known is a link that does not work.');
    }

    public function test_a_browser_signed_in_again_to_another_session_gives_nothing_for_the_first_sessions_reauthentication_by_any_form(): void
    {
        $made = $this->withAuthenticator();
        [, $client, $headers] = $this->signedInWithToken($made);
        $reauthenticationId = $this->askForReauthentication($client->redirect_uris[0], $headers);
        $this->cookie = null;
        $this->signInWithPassword($this->addressOf($made['person']));
        $this->browse('POST', '/signIn/secondFactor/recoveryCode', ['code' => $made['recoveryCodes'][0]]);
        $this->assertCount(2, $this->sessionsOf($made['person']));
        $back = '/signedIn?'.http_build_query(['state' => 'state-of-the-sample-client', 'error' => 'signInNeeded']);

        $this->assertSame($back, $this->pathOf($this->browse('GET', '/signIn/secondFactor/reauthentication/'.$reauthenticationId)));
        foreach (['code' => $this->nextCode($made['secret']), 'recoveryCode' => $made['recoveryCodes'][1], 'passkey' => '{}'] as $way => $answer) {
            $field = $way === 'passkey' ? 'answer' : 'code';
            $this->assertSame($back, $this->pathOf($this->browse('POST', '/signIn/secondFactor/reauthentication/'.$reauthenticationId.'/'.$way, [$field => $answer])), $way);
        }

        $this->assertNull($this->reauthentication($reauthenticationId)->given_at);
        $this->assertSame(9, $this->factors->unusedRecoveryCodes($made['person']), 'Nothing was checked.');
    }

    public function test_a_right_answer_pressed_twice_is_sent_back_to_the_client_both_times_and_gives_the_reauthentication_once(): void
    {
        $made = $this->withAuthenticator();
        [, $client, $headers] = $this->signedInWithToken($made);
        $reauthenticationId = $this->askForReauthentication($client->redirect_uris[0], $headers);
        $code = $this->nextCode($made['secret']);

        $first = $this->browse('POST', '/signIn/secondFactor/reauthentication/'.$reauthenticationId.'/code', ['code' => $code]);
        $given = $this->reauthentication($reauthenticationId)->given_at;
        $second = $this->browse('POST', '/signIn/secondFactor/reauthentication/'.$reauthenticationId.'/code', ['code' => $code]);

        $this->assertNotNull($given);
        $this->assertSame((string) $first->headers->get('Location'), (string) $second->headers->get('Location'));
        $this->assertStringStartsWith($client->redirect_uris[0].'?', (string) $second->headers->get('Location'));
        $this->travel(SecondPress::SECONDS + 1)->seconds();
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('POST', '/signIn/secondFactor/reauthentication/'.$reauthenticationId.'/code', ['code' => $code])), 'Later it is no longer the same answer.');
        $this->assertSame(0, DB::table('security_events')->where('subject', 'secondFactor:session:'.$this->sessionsOf($made['person'])[0]->public_id)->count());
    }

    public function test_the_step_gives_no_reauthentication_on_a_browser_signed_in_to_another_session_of_the_same_person(): void
    {
        $made = $this->withAuthenticator();
        [$asking, $client, $headers] = $this->signedInWithToken($made);
        $reauthenticationId = $this->askForReauthentication($client->redirect_uris[0], $headers);
        $otherBrowser = $this->app->make(SignInSessions::class)->start($made['person'], SignInFactor::Password, CallerFixture::DEVICE, CallerFixture::ADDRESS);

        $refused = $this->step()->finishReauthentication($this->reauthentication($reauthenticationId), $otherBrowser, SignInFactor::AuthenticatorCode);

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame('notFound', $refused->code->value);
        $this->assertNull($this->reauthentication($reauthenticationId)->given_at, 'The reauthentication\'s own session is never taken for the browser\'s.');
        $given = $this->step()->finishReauthentication($this->reauthentication($reauthenticationId), $asking, SignInFactor::AuthenticatorCode);
        $this->assertInstanceOf(Reauthentication::class, $given, 'The browser of the session that asked gives it.');
    }

    public function test_a_passkey_gives_a_reauthentication_on_the_step(): void
    {
        $made = $this->withPasskey();
        $this->signInWithPassword($this->addressOf($made['person']));
        $step = $this->browse('GET', '/signIn/secondFactor');
        $this->browse('POST', '/signIn/secondFactor/passkey', ['answer' => $made['device']->answer($this->passkeyOptionsOn($step))]);
        $session = $this->sessionsOf($made['person'])[0];
        $client = $this->callers->client();
        $tokens = $this->callers->exchange($client, $this->callers->authorize($session, $client));
        $reauthenticationId = $this->askForReauthentication($client['client']->redirect_uris[0], ['Authorization' => 'Bearer '.$tokens['access_token']]);

        $page = $this->browse('GET', '/signIn/secondFactor/reauthentication/'.$reauthenticationId);
        $given = $this->browse('POST', '/signIn/secondFactor/reauthentication/'.$reauthenticationId.'/passkey', ['answer' => $made['device']->answer($this->passkeyOptionsOn($page))]);

        $this->assertStringStartsWith($client['client']->redirect_uris[0].'?', (string) $given->headers->get('Location'));
        $this->assertNotNull($this->reauthentication($reauthenticationId)->given_at);
    }

    public function test_a_person_with_no_second_factor_is_sent_back_to_the_reauthentications_own_page(): void
    {
        $signedIn = $this->browserSignedIn();
        $reauthenticationId = $this->askForReauthentication($signedIn['client']->redirect_uris[0], $signedIn['headers']);

        $this->assertSame('/signIn/reauthentication/'.$reauthenticationId, $this->pathOf($this->browse('GET', '/signIn/secondFactor/reauthentication/'.$reauthenticationId)));
        $this->browse('GET', '/signIn/reauthentication/'.$reauthenticationId)->assertStatus(200);
        $this->assertNull($this->step()->forReauthentication($this->reauthentication($reauthenticationId)));
        $this->expectException(\LogicException::class);
        $this->step()->finishReauthentication($this->reauthentication($reauthenticationId), $signedIn['session'], SignInFactor::Password);
    }

    /**
     * A person signed in through the step, and a token a client got for that browser's session.
     *
     * @param  array{person: Person, secret: string, recoveryCodes: list<string>}  $made  The person and their app.
     * @return array{0: SignInSession, 1: Client, 2: array<string, string>}
     */
    private function signedInWithToken(array $made): array
    {
        $session = $this->signInWithCode($made);
        $client = $this->callers->client();
        $tokens = $this->callers->exchange($client, $this->callers->authorize($session, $client));

        return [$session, $client['client'], ['Authorization' => 'Bearer '.$tokens['access_token']]];
    }

    /**
     * Ask for a reauthentication for registering a client, through the API.
     *
     * @param  string  $returnAddress  The client's registered address.
     * @param  array<string, string>  $headers  The token.
     */
    private function askForReauthentication(string $returnAddress, array $headers): string
    {
        $asked = $this->callOperation('POST', '/api/v1/tokens/current/requestReauthentication', [
            'operationId' => 'registerClient',
            'pathParameters' => (object) [],
            'returnAddress' => $returnAddress,
            'state' => 'state-of-the-sample-client',
        ], $headers);
        $asked->assertStatus(201);

        return (string) $asked->json('id');
    }

    /**
     * The reauthentication, read again.
     *
     * @param  string  $reauthenticationId  Its id.
     */
    private function reauthentication(string $reauthenticationId): Reauthentication
    {
        return (new Reauthentication)->newQuery()->where('public_id', $reauthenticationId)->firstOrFail();
    }

    /**
     * The text of the element with a test id on a page.
     *
     * @param  TestResponse<Response>  $page  The page.
     * @param  string  $testId  The element's test id.
     */
    private function textOf(TestResponse $page, string $testId): string
    {
        $this->assertSame(1, preg_match('#data-testid="'.preg_quote($testId, '#').'"[^>]*>(.*?)</p>#s', (string) $page->getContent(), $found));

        return strip_tags(($found[1] ?? ''));
    }

    /**
     * Give a person a role over the members area.
     *
     * @param  Person  $person  The person.
     */
    private function giveRole(Person $person): void
    {
        $levels = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = $area === Area::Members ? Level::Manage : Level::None;
        }
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Role '.$this->app->make(PublicIdGenerator::class)->next()->value, new AreaLevels($levels), []));
        $this->app->make(RoleGrantService::class)->give($person, $role, null, ActedBy::system());
    }
}
