<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignIn;

use App\Http\Controllers\Api\FrontendSignIn\IssueSignInCode;
use App\Services\SignIn\ClientService;
use App\Support\FirstParty\FirstPartyCall;
use Illuminate\Support\Facades\DB;

/**
 * The one-time code of a signed-in browser, through a first-party frontend, for the key's own client only (API-13,
 * API-14).
 */
final class IssueSignInCodeTest extends FrontendSignInTestCase
{
    public function test_a_browser_not_signed_in_is_answered_sign_in_needed_and_no_code_is_written(): void
    {
        $codes = DB::table('oauth_auth_codes')->count();

        $this->askCode($this->newHandle())['response']->assertStatus(401)->assertJsonPath('error.code', 'signInNeeded');
        $unknown = $this->askCode(str_repeat('a', 40))['response'];

        $unknown->assertStatus(401)->assertJsonPath('error.code', 'signInNeeded');
        $this->assertNotSame(str_repeat('a', 40), $unknown->headers->get(FirstPartyCall::HANDLE_HEADER), 'A handle never given is not adopted.');
        $this->assertSame($codes, DB::table('oauth_auth_codes')->count());
    }

    public function test_the_code_is_for_the_keys_own_client_and_another_clients_address_is_refused(): void
    {
        $signedIn = $this->signedIn();
        [$other] = $this->newFrontend();
        $codes = DB::table('oauth_auth_codes')->count();

        $refused = $this->askCode($signedIn['handle'], $other->origin.'/sign-in/return')['response'];

        $refused->assertStatus(422)->assertJsonPath('error.code', 'redirectUriRefused');
        $this->assertSame(['redirectUri'], array_keys((array) $refused->json('error.fields')));
        $this->assertSame($codes, DB::table('oauth_auth_codes')->count());
    }

    public function test_a_client_removed_while_the_call_is_answered_is_refused_as_a_removed_client_and_no_code_is_written(): void
    {
        $signedIn = $this->signedIn();
        $codes = DB::table('oauth_auth_codes')->count();
        $clients = $this->app->make(ClientService::class);
        $client = $this->frontend->client;
        $this->app->afterResolving(IssueSignInCode::class, static function () use ($clients, $client): void {
            $clients->remove($client);
        });

        $refused = $this->askCode($signedIn['handle'])['response'];

        $refused->assertStatus(422)->assertJsonPath('error.code', 'redirectUriRefused');
        $this->assertSame(['redirectUri'], array_keys((array) $refused->json('error.fields')));
        $this->assertSame([], array_filter($this->log->entries(), static fn (array $entry): bool => ($entry['context']['exception'] ?? null) instanceof \Throwable), 'A client removed a moment before is no failure of the server.');
        $this->assertSame($codes, DB::table('oauth_auth_codes')->count());
    }

    public function test_a_challenge_that_is_not_made_with_sha_256_is_malformed(): void
    {
        $signedIn = $this->signedIn();

        foreach (['of the right length, but no digest so encoded' => str_repeat('A', 42).'B', 'too short' => 'abc'] as $what => $challenge) {
            $refused = $this->callOperation('POST', self::CODES, ['redirectUri' => $this->returnUrl(), 'codeChallenge' => $challenge], $this->through($signedIn['handle']));

            $refused->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
            $this->assertSame(['codeChallenge'], array_keys((array) $refused->json('error.fields')), $what);
        }
    }

    public function test_a_code_is_exchanged_once(): void
    {
        $signedIn = $this->signedIn();
        $asked = $this->askCode($signedIn['handle']);
        $code = (string) $asked['response']->json('code');

        $this->exchange($code, $asked['verifier'])->assertStatus(200);
        $this->exchange($code, $asked['verifier'])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_a_field_the_operation_does_not_declare_and_a_token_beside_the_key_are_refused(): void
    {
        $signedIn = $this->signedIn();
        $token = $this->callers->signedIn();

        $field = $this->callOperation('POST', self::CODES, ['redirectUri' => $this->returnUrl(), 'codeChallenge' => str_repeat('A', 43), 'clientId' => $this->frontend->client->public_id], $this->through($signedIn['handle']));
        $withToken = $this->callOperation('POST', self::CODES, ['redirectUri' => $this->returnUrl(), 'codeChallenge' => str_repeat('A', 43)], $this->through($signedIn['handle'], $token['headers']));

        $field->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertSame(['clientId'], array_keys((array) $field->json('error.fields')));
        $withToken->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertSame(['Authorization'], array_keys((array) $withToken->json('error.fields')));
    }
}
