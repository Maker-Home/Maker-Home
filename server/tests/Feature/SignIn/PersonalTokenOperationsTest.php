<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Contracts\SignIn\ReauthenticationRepository;
use App\Enums\SignIn\SignInFactor;
use App\Enums\SignIn\SignInSessionEnd;
use App\Models\People\Person;
use App\Models\SignIn\Client;
use App\Models\SignIn\Reauthentication as ReauthenticationRecord;
use App\Models\SignIn\SignInSession;
use Illuminate\Support\Facades\DB;

/**
 * The operations listPersonalTokens, makePersonalToken and revokePersonalToken (docs/design.md API-18,
 * D128, R52, PRM-14): a member makes a token for their own scripts, sees it once, lists and revokes it.
 * It carries the scope everything, as its person's own sign-in does, and it ends when the setting says. Making one asks a standing reauthentication (SEC-59).
 * Another person's are refused under their path, and not found under the caller's.
 */
final class PersonalTokenOperationsTest extends SignInTestCase
{
    public function test_making_a_token_asks_a_standing_reauthentication_that_covers_the_next_one_for_its_time(): void
    {
        $signedIn = $this->callers->signedIn();
        $path = '/api/v1/people/'.$signedIn['person']->public_id.'/personalTokens';

        $this->callOperation('POST', $path, ['name' => 'Unproven script'], $signedIn['headers'])->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->prove($signedIn);
        $this->callOperation('POST', $path, ['name' => 'Proven script'], $signedIn['headers'])->assertStatus(201);
        $this->callOperation('POST', $path, ['name' => 'Second script'], $signedIn['headers'])->assertStatus(201);

        $names = array_column((array) $this->callOperation('GET', $path, headers: $signedIn['headers'])->json('items'), 'name');
        $this->assertEqualsCanonicalizing(['Proven script', 'Second script'], $names, 'The reauthentication stands for the second, and nothing was made without it.');
    }

    public function test_a_member_makes_a_token_shown_once_that_works_with_its_own_scope_and_end(): void
    {
        $signedIn = $this->callers->signedIn();
        $this->settings->set('personalTokenSeconds', 86_400);
        $this->prove($signedIn);

        $response = $this->callOperation('POST', '/api/v1/people/'.$signedIn['person']->public_id.'/personalTokens', ['name' => 'Calendar script'], $signedIn['headers']);

        $response->assertStatus(201)->assertJsonPath('personalToken.name', 'Calendar script')->assertJsonPath('personalToken.lastUsedAt', null);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $token = (string) $response->json('token');
        $this->assertSame(now()->utc()->addDay()->format('Y-m-d\TH:i'), substr((string) $response->json('personalToken.expiresAt'), 0, 16));
        $this->callOperation('GET', '/api/v1/tokens/current', headers: ['Authorization' => 'Bearer '.$token])
            ->assertStatus(200)->assertJsonPath('scopes', ['everything'])->assertJsonPath('personalTokenId', $response->json('personalToken.id'));
        $signature = explode('.', $token)[2] ?? $token;
        foreach (['oauth_access_tokens' => 'user_id', 'sign_in_sessions' => 'public_id'] as $table => $naming) {
            $row = (array) DB::table($table)->where($naming, $response->json('personalToken.id'))->first();
            $this->assertNotSame([], $row);
            foreach ($row as $column => $value) {
                $this->assertStringNotContainsString($signature, (string) json_encode($value), "The token is not kept in {$table}.{$column}.");
            }
        }
        $this->assertSame(0, DB::table('audit_entries')->where('changes', 'like', '%'.substr($token, -40).'%')->count(), 'The token is in no audit entry.');
    }

    public function test_a_personal_token_lists_its_persons_tokens_and_revokes_itself_and_makes_none(): void
    {
        $personal = $this->callers->withPersonalToken();
        $person = $personal['person']->public_id;

        $this->callOperation('POST', '/api/v1/people/'.$person.'/personalTokens', ['name' => 'Another'], $personal['headers'])->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('GET', '/api/v1/people/'.$person.'/personalTokens', headers: $personal['headers'])->assertStatus(200)->assertJsonCount(1, 'items');
        $this->callOperation('DELETE', '/api/v1/people/'.$person.'/personalTokens/'.$personal['session']->public_id, headers: $personal['headers'])->assertStatus(204);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $personal['headers'])->assertStatus(401);
    }

    public function test_a_member_lists_their_live_tokens_with_when_each_was_last_used(): void
    {
        $signedIn = $this->callers->signedIn();
        $used = $this->callers->withPersonalToken($signedIn['person']);
        $unused = $this->callers->withPersonalToken($signedIn['person']);
        $revoked = $this->callers->withPersonalToken($signedIn['person']);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $used['headers'])->assertStatus(200);
        $this->callOperation('DELETE', '/api/v1/people/'.$signedIn['person']->public_id.'/personalTokens/'.$revoked['session']->public_id, headers: $signedIn['headers'])->assertStatus(204);

        $response = $this->callOperation('GET', '/api/v1/people/'.$signedIn['person']->public_id.'/personalTokens', headers: $signedIn['headers']);

        $response->assertStatus(200)->assertJsonCount(2, 'items')->assertJsonPath('nextCursor', null);
        $this->assertSame([$unused['session']->public_id, $used['session']->public_id], array_column((array) $response->json('items'), 'id'));
        $this->assertNull($response->json('items.0.lastUsedAt'));
        $this->assertIsString($response->json('items.1.lastUsedAt'));
        $this->assertStringNotContainsString($used['token'], (string) $response->getContent());
    }

    public function test_revoking_a_token_stops_it_at_once(): void
    {
        $signedIn = $this->callers->signedIn();
        $personal = $this->callers->withPersonalToken($signedIn['person']);

        $response = $this->callOperation('DELETE', '/api/v1/people/'.$signedIn['person']->public_id.'/personalTokens/'.$personal['session']->public_id, headers: $signedIn['headers']);

        $response->assertStatus(204);
        $this->assertSame(SignInSessionEnd::Revoked, $this->stored($personal['session'])->end_reason);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $personal['headers'])->assertStatus(401);
        $this->callOperation('DELETE', '/api/v1/people/'.$signedIn['person']->public_id.'/personalTokens/'.$personal['session']->public_id, headers: $signedIn['headers'])->assertStatus(404);
    }

    public function test_another_persons_tokens_are_refused_under_their_path_and_not_found_under_the_callers(): void
    {
        $signedIn = $this->callers->signedIn();
        $other = $this->callers->withPersonalToken();
        $theirs = '/api/v1/people/'.$other['person']->public_id.'/personalTokens';

        $this->callOperation('GET', $theirs, headers: $signedIn['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('POST', $theirs, ['name' => 'Mine now'], $signedIn['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('DELETE', $theirs.'/'.$other['session']->public_id, headers: $signedIn['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $notTheirs = $this->callOperation('DELETE', '/api/v1/people/'.$signedIn['person']->public_id.'/personalTokens/'.$other['session']->public_id, headers: $signedIn['headers']);
        $missing = $this->callOperation('DELETE', '/api/v1/people/'.$signedIn['person']->public_id.'/personalTokens/'.$signedIn['session']->public_id, headers: $signedIn['headers']);

        $notTheirs->assertStatus(404);
        $this->assertSame($missing->getContent(), $notTheirs->getContent(), 'A browser session is not a personal token, and another person\'s token is not found the same way.');
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $other['headers'])->assertStatus(200);
    }

    public function test_a_write_made_with_a_personal_token_or_a_client_s_token_names_its_session_in_the_trail(): void
    {
        $signedIn = $this->callers->signedIn();
        $personal = $this->callers->withPersonalToken($signedIn['person']);
        $path = '/api/v1/people/'.$signedIn['person']->public_id;

        $this->callOperation('PATCH', $path, ['phone' => '+1 555 020 0001'], $this->withTagOf($path, $personal['headers']))->assertStatus(200);
        $byPersonal = DB::table('audit_entries')->where('actor_person_id', $signedIn['person']->public_id)->where('operation_id', 'changePerson')->pluck('sign_in_session_id')->unique()->values()->all();
        $this->callOperation('PATCH', $path, ['phone' => '+1 555 020 0002'], $this->withTagOf($path, $signedIn['headers']))->assertStatus(200);
        $byBoth = DB::table('audit_entries')->where('actor_person_id', $signedIn['person']->public_id)->where('operation_id', 'changePerson')->pluck('sign_in_session_id')->unique()->values()->all();

        $this->assertSame([$personal['session']->public_id], $byPersonal);
        $this->assertEqualsCanonicalizing([$personal['session']->public_id, $signedIn['session']->public_id], $byBoth);
    }

    public function test_each_refuses_an_undeclared_field(): void
    {
        $signedIn = $this->callers->signedIn();
        $personal = $this->callers->withPersonalToken($signedIn['person']);
        $base = '/api/v1/people/'.$signedIn['person']->public_id.'/personalTokens';

        $this->callOperation('POST', $base, ['name' => 'Script', 'scope' => 'everything'], $signedIn['headers'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['scope']]]);
        $this->callOperation('POST', $base, ['name' => ''], $signedIn['headers'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['name']]]);
        $this->callOperation('GET', $base.'?name=Script', headers: $signedIn['headers'])->assertStatus(400);
        $this->callOperation('DELETE', $base.'/'.$personal['session']->public_id.'?soon=1', headers: $signedIn['headers'])->assertStatus(400);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $personal['headers'])->assertStatus(200);
    }

    /**
     * Ask for a reauthentication to make one of the caller's own personal tokens, and give it as the sign-in
     * page would.
     *
     * @param  array{person: Person, session: SignInSession, client: Client, headers: array<string, string>}  $caller  The caller.
     */
    private function prove(array $caller): void
    {
        $asked = $this->callOperation('POST', '/api/v1/tokens/current/requestReauthentication', [
            'operationId' => 'makePersonalToken',
            'pathParameters' => (object) ['personId' => $caller['person']->public_id],
            'returnAddress' => $caller['client']->redirect_uris[0],
            'state' => 'state-of-the-sample-client',
        ], $caller['headers']);
        $asked->assertStatus(201);
        $reauthentications = $this->app->make(ReauthenticationRepository::class);
        $reauthentication = $reauthentications->findPendingForBrowser((string) $asked->json('id'), $caller['session']);
        $this->assertNotNull($reauthentication);
        $this->assertInstanceOf(ReauthenticationRecord::class, $reauthentications->grant($reauthentication, $caller['session'], SignInFactor::AuthenticatorCode));
    }
}
