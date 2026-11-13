<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

/**
 * The operations readCurrentToken and revokeCurrentToken (docs/design.md API-15, SSO-14, SEC-21): what
 * the server holds about the token in use, and revoking it while its session goes on.
 */
final class TokenOperationsTest extends SignInTestCase
{
    public function test_the_current_token_is_answered_as_declared_and_not_stored(): void
    {
        $signedIn = $this->callers->signedIn(secondFactor: false);

        $response = $this->callOperation('GET', '/api/v1/tokens/current', headers: $signedIn['headers']);

        $response->assertStatus(200)
            ->assertJsonPath('personId', $signedIn['person']->public_id)
            ->assertJsonPath('clientId', $signedIn['client']->public_id)
            ->assertJsonPath('personalTokenId', null)
            ->assertJsonPath('signInSessionId', $signedIn['session']->public_id)
            ->assertJsonPath('rolePowersLive', false)
            ->assertJsonPath('rolePowersUntil', null)
            ->assertJsonCount(1, 'factors');
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString($signedIn['token'], (string) $response->getContent(), 'The token itself is never answered.');
    }

    public function test_a_personal_token_names_itself_and_no_client_session_or_factor(): void
    {
        $personal = $this->callers->withPersonalToken();

        $response = $this->callOperation('GET', '/api/v1/tokens/current', headers: $personal['headers']);

        $response->assertStatus(200)
            ->assertJsonPath('personId', $personal['person']->public_id)
            ->assertJsonPath('clientId', null)
            ->assertJsonPath('personalTokenId', $personal['session']->public_id)
            ->assertJsonPath('signInSessionId', null)
            ->assertJsonPath('scope', 'personalToken')
            ->assertJsonPath('factors', [])
            ->assertJsonPath('rolePowersLive', false);
    }

    public function test_a_roles_powers_count_after_a_second_factor_and_stop_after_their_idle_time(): void
    {
        $admin = $this->callers->admin();

        $live = $this->callOperation('GET', '/api/v1/tokens/current', headers: $admin['headers']);
        $this->travel($this->settings->integer('rolePowersIdleSeconds') + 60)->seconds();
        $idle = $this->callOperation('GET', '/api/v1/tokens/current', headers: $admin['headers']);
        $again = $this->callOperation('GET', '/api/v1/tokens/current', headers: $admin['headers']);

        $live->assertStatus(200)->assertJsonPath('rolePowersLive', true);
        $this->assertIsString($live->json('rolePowersUntil'));
        $idle->assertStatus(200)->assertJsonPath('rolePowersLive', false)->assertJsonPath('rolePowersUntil', null);
        $this->assertFalse($again->json('rolePowersLive'), 'Using the session again does not bring the powers back: only the second factor does.');
    }

    public function test_the_current_token_refuses_an_undeclared_field_and_a_call_with_no_token(): void
    {
        $signedIn = $this->callers->signedIn();

        $this->callOperation('GET', '/api/v1/tokens/current?verbose=1', headers: $signedIn['headers'])
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['verbose']]]);
        $this->callOperation('GET', '/api/v1/tokens/current')->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
    }

    public function test_revoking_the_current_token_ends_it_and_its_renewal_value_and_not_its_session(): void
    {
        $signedIn = $this->callers->signedIn();
        $other = $this->callers->signedIn($signedIn['person']);

        $response = $this->callOperation('DELETE', '/api/v1/tokens/current', headers: $signedIn['headers']);

        $response->assertStatus(204)->assertContent('');
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $signedIn['headers'])->assertStatus(401);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $other['headers'])->assertStatus(200);
        $this->assertNull($this->stored($signedIn['session'])->ended_at);
        $this->tokenAddress([
            'grant_type' => 'refresh_token',
            'client_id' => $signedIn['client']->public_id,
            'client_secret' => $signedIn['secret'],
            'refresh_token' => $signedIn['refreshToken'],
        ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $after = $this->stored($signedIn['session']);
        $this->assertNull($after->ended_at, 'A renewal value revoked with its token is refused and is no copy: the session goes on.');
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $other['headers'])->assertStatus(200);
    }

    public function test_revoking_refuses_an_undeclared_field_and_a_personal_token(): void
    {
        $signedIn = $this->callers->signedIn();
        $personal = $this->callers->withPersonalToken();

        $this->callOperation('DELETE', '/api/v1/tokens/current', ['everywhere' => true], $signedIn['headers'])->assertStatus(400);
        $this->callOperation('DELETE', '/api/v1/tokens/current', headers: $personal['headers'])->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $personal['headers'])->assertStatus(200);
    }
}
