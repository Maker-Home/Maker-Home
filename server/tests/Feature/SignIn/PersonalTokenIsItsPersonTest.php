<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Contracts\People\SignInAddresses;
use App\Enums\SignIn\SignInSessionEnd;
use App\Enums\SignIn\SignInSessionType;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use App\Support\PublicIdGenerator;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;

/**
 * A personal token is an extension of its person's own sign-in (docs/design.md API-18, PRM-14, SEC-59): it
 * carries the scope everything and stands for a reauthentication, and the one closure shuts it out of the
 * twelve operations that change how its person signs in or make a token or a key, each of which changes
 * nothing for it. Revoked, it is refused at the next call, and its person's sign-in is as it was. The upgrade
 * that gave it the scope everything ends every token made with the old scope, which the check of a caller
 * refuses.
 */
final class PersonalTokenIsItsPersonTest extends SignInTestCase
{
    /** The scope every personal token carried before it carried everything. */
    private const string OLD_SCOPE = 'personalToken';

    public function test_the_three_operations_it_reaches_that_make_a_token_or_a_key_refuse_it_and_make_nothing(): void
    {
        $signedIn = $this->callers->signedIn();
        $person = $signedIn['person'];
        $personal = $this->callers->withPersonalToken($person);
        $before = $this->signInOf($person);
        $keys = DB::table('integration_keys')->count();
        $calls = [
            ['POST', '/api/v1/people/'.$person->public_id.'/personalTokens', ['name' => 'Another script']],
            ['POST', '/api/v1/integrationKeys', ['name' => 'A key', 'permissions' => ['members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view']]],
            ['POST', '/api/v1/integrationKeys/'.$this->unknownId().'/replace', null],
        ];

        foreach ($calls as [$method, $path, $body]) {
            $this->callOperation($method, $path, $body, $personal['headers'])->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        }
        $this->assertSame($before, $this->signInOf($person));
        $this->assertSame($keys, DB::table('integration_keys')->count());
    }

    public function test_the_nine_first_party_operations_that_change_how_its_person_signs_in_refuse_it_and_change_nothing(): void
    {
        $signedIn = $this->callers->signedIn();
        $person = $signedIn['person'];
        $personal = $this->callers->withPersonalToken($person);
        $before = $this->signInOf($person);
        $own = '/api/v1/people/'.$person->public_id;
        $calls = [
            ['PUT', $own.'/password', ['currentPassword' => 'anything', 'newPassword' => 'a new long password of words']],
            ['POST', $own.'/ownSignInAddressChanges', ['address' => 'taken-'.$person->public_id.'@example.org']],
            ['POST', $own.'/authenticatorSetUps', null],
            ['POST', $own.'/authenticators', ['setUpId' => $this->unknownId(), 'code' => '123456']],
            ['DELETE', $own.'/authenticators/'.$this->unknownId(), null],
            ['POST', $own.'/recoveryCodeSets', null],
            ['POST', $own.'/passkeySetUps', null],
            ['POST', $own.'/passkeys', ['response' => '{}']],
            ['DELETE', $own.'/passkeys/'.$this->unknownId(), null],
        ];

        foreach ($calls as [$method, $path, $body]) {
            // The first-party step refuses a call without a frontend's key before the closure is reached.
            $this->callOperation($method, $path, $body, $personal['headers'])->assertStatus(403)
                ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'system.signIn.pass');
        }
        $this->assertSame($before, $this->signInOf($person));
    }

    public function test_a_revoked_token_is_refused_at_the_next_call_and_its_persons_sign_in_is_as_it_was(): void
    {
        $signedIn = $this->callers->signedIn();
        $person = $signedIn['person'];
        $personal = $this->callers->withPersonalToken($person);
        $other = $this->callers->withPersonalToken($person);
        $this->callOperation('PATCH', '/api/v1/people/'.$person->public_id, ['phone' => '+1 555 020 0003'], $this->withTagOf('/api/v1/people/'.$person->public_id, $personal['headers']))->assertStatus(200);
        $before = $this->signInOf($person);

        $this->callOperation('DELETE', '/api/v1/people/'.$person->public_id.'/personalTokens/'.$personal['session']->public_id, headers: $signedIn['headers'])->assertStatus(204);

        $this->callOperation('GET', '/api/v1/tokens/current', headers: $personal['headers'])->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperation('PATCH', '/api/v1/people/'.$person->public_id, ['phone' => '+1 555 020 0004'], $this->withTagOf('/api/v1/people/'.$person->public_id, $personal['headers']))->assertStatus(401);
        $after = $this->signInOf($person);
        $this->assertSame([$personal['session']->public_id], array_values(array_diff($before['personalTokens'], $after['personalTokens'])), 'Only the token revoked has ended.');
        $before['personalTokens'] = $after['personalTokens'];
        $this->assertSame($before, $after);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $other['headers'])->assertStatus(200);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $signedIn['headers'])->assertStatus(200);
    }

    public function test_it_stands_for_a_reauthentication_where_a_browsers_token_still_needs_its_own(): void
    {
        $signedIn = $this->callers->signedIn();
        $person = $signedIn['person'];
        $personal = $this->callers->withPersonalToken($person);
        $path = '/api/v1/people/'.$person->public_id.'/calendarFeed/resetAddress';

        $this->callOperation('POST', $path, headers: $signedIn['headers'])->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->callOperation('POST', $path, headers: $personal['headers'])->assertStatus(201);
    }

    public function test_the_upgrade_ends_every_token_of_the_old_scope_which_the_check_of_a_caller_refuses_and_leaves_a_browsers_session(): void
    {
        $signedIn = $this->callers->signedIn();
        $person = $signedIn['person'];
        $personal = $this->callers->withPersonalToken($person);
        $old = $this->tokenOfTheOldScope($personal['session']);

        $this->callOperation('GET', '/api/v1/tokens/current', headers: ['Authorization' => 'Bearer '.$old])->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $personal['headers'])->assertStatus(200);

        $this->upgrade();

        $session = (new SignInSession)->newQuery()->whereKey($personal['session']->id)->sole();
        $this->assertNotNull($session->ended_at);
        $this->assertSame(SignInSessionEnd::Revoked, $session->end_reason);
        $this->assertSame(0, DB::table('oauth_access_tokens')->where('user_id', $session->public_id)->where('revoked', false)->count());
        $this->assertSame(1, DB::table('audit_entries')->where('record_public_id', $session->public_id)->where('cause', 'migration:personalTokenScope')->count());
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $personal['headers'])->assertStatus(401);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $signedIn['headers'])->assertStatus(200);
        $this->assertNull((new SignInSession)->newQuery()->whereKey($signedIn['session']->id)->sole()->ended_at);

        $this->upgrade();
        $this->assertSame(1, DB::table('audit_entries')->where('record_public_id', $session->public_id)->where('cause', 'migration:personalTokenScope')->count(), 'A second run ends nothing more.');
    }

    /**
     * What a person's sign-in is made of: their password, their sign-in address, their second factors, their
     * personal tokens still open and the keys they made.
     *
     * @param  Person  $person  The person.
     * @return array{password: mixed, address: ?string, authenticators: int, passkeys: int, recoveryCodes: int, personalTokens: list<string>, keys: int}
     */
    private function signInOf(Person $person): array
    {
        /** @var list<string> $tokens */
        $tokens = DB::table('sign_in_sessions')->where('person_id', $person->id)->where('type', SignInSessionType::PersonalToken->value)
            ->whereNull('ended_at')->orderBy('id')->pluck('public_id')->all();

        return [
            'password' => DB::table('passwords')->where('person_id', $person->id)->value('hash'),
            'address' => $this->app->make(SignInAddresses::class)->of($person)?->value,
            'authenticators' => DB::table('authenticators')->where('person_id', $person->id)->count(),
            'passkeys' => DB::table('passkeys')->where('person_id', $person->id)->count(),
            'recoveryCodes' => DB::table('recovery_codes')->where('person_id', $person->id)->count(),
            'personalTokens' => $tokens,
            'keys' => DB::table('integration_keys')->where('made_by_person', $person->public_id)->count(),
        ];
    }

    /**
     * A token on a personal token's session that carries the scope every personal token carried before, as
     * one made then does: the old scope is named to Passport for the making alone.
     *
     * @param  SignInSession  $session  The personal token's session.
     */
    private function tokenOfTheOldScope(SignInSession $session): string
    {
        $scopes = Passport::$scopes;
        Passport::tokensCan([...$scopes, self::OLD_SCOPE => self::OLD_SCOPE]);
        try {
            return $session->createToken('Made before', [self::OLD_SCOPE])->accessToken;
        } finally {
            Passport::tokensCan($scopes);
        }
    }

    /**
     * An id that names nothing.
     */
    private function unknownId(): string
    {
        return $this->app->make(PublicIdGenerator::class)->next()->value;
    }

    /**
     * Run the upgrade that ends the tokens of the old scope, in one transaction, as the upgrade would.
     */
    private function upgrade(): void
    {
        $migration = require database_path('migrations/2026_11_19_500101_end_personal_tokens_of_the_old_scope.php');
        DB::transaction(static function () use ($migration): void {
            $migration->up();
        });
    }
}
