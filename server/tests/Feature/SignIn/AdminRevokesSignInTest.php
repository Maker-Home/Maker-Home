<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Contracts\Permissions\SystemAdmins;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\SignIn\SignInSessionEnd;
use App\Models\Badges\BadgeEnrollment;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Models\SignIn\SignInSession;
use App\Services\Badges\BadgeEnrollments;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Services\SignIn\PersonalTokenService;
use App\Support\ActedBy;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use Database\Fixtures\PersonFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Feature\IntegrationKeys\IntegrationKeysTestCase;
use Tests\Support\Badges\PhoneKey;

/**
 * An admin lists and ends a person's sign-in sessions and lists and revokes their personal tokens
 * (docs/design.md API-18, SEC-21, PRM-14, PRM-15, AUD-1), through the person's own five operations and the
 * permission `members.signIn.revoke`, which a person holds for their own and a role carries apart from the
 * levels for anyone. The lists answer no secret; an end by another is recorded as ended by an admin, and a
 * token revoked by another tells its person; each act is in the person's history under the caller, naming
 * the token. The global admin, a key given the permission and an admin's personal token may do the same.
 * A caller without the permission, one not shown the person's sign-in (a payer, a guardian, another adult
 * of the household, whatever role they hold), an admin's token narrowed without the admin work, or a caller
 * whose role's powers are not live, reaches none of it, and nobody makes a token for another person.
 */
final class AdminRevokesSignInTest extends IntegrationKeysTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->forgetInstance(PersonalTokenService::class);
        $this->freezeTime();
    }

    public function test_an_admin_lists_another_persons_sessions_and_tokens_with_no_secret(): void
    {
        $admin = $this->revoker();
        $person = $this->callers->signedIn();
        $personal = $this->callers->withPersonalToken($person['person']);

        $sessions = $this->callOperation('GET', $this->base($person['person']).'/signInSessions', headers: $admin['headers'])->assertStatus(200);
        $tokens = $this->callOperation('GET', $this->base($person['person']).'/personalTokens', headers: $admin['headers'])->assertStatus(200);

        $this->assertSame([$person['session']->public_id], array_column((array) $sessions->json('items'), 'id'));
        $sessions->assertJsonPath('items.0.device', 'Sample browser on a sample computer')->assertJsonPath('items.0.current', false);
        $tokens->assertJsonPath('items.0.id', $personal['session']->public_id)->assertJsonPath('items.0.name', (string) $personal['session']->name)
            ->assertJsonPath('items.0.createdAt', now()->utc()->format('Y-m-d\TH:i:s\Z'));
        $this->assertCount(1, (array) $tokens->json('items'));
        foreach ([$sessions, $tokens] as $response) {
            $this->assertSame('no-store', $response->headers->get('Cache-Control'));
            $this->assertNoSecretIn($response, [$person['token'], $person['refreshToken'], $personal['token'], ...$this->oauthIdsOf($person['session'], $personal['session'])]);
        }
    }

    public function test_an_admin_ends_one_session_and_its_token_is_refused_at_once(): void
    {
        $admin = $this->revoker();
        $person = $this->callers->signedIn();

        $this->callOperation('DELETE', $this->base($person['person']).'/signInSessions/'.$person['session']->public_id, headers: $admin['headers'])->assertStatus(204);

        $this->assertSame(SignInSessionEnd::EndedByAdmin, $this->stored($person['session'])->end_reason);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $person['headers'])->assertStatus(401);
        $this->assertTrailNames($admin['person'], $person['person'], $person['session'], 'endSignInSession', null);
    }

    public function test_an_admin_ends_all_sessions_revokes_the_phones_and_leaves_the_tokens(): void
    {
        $admin = $this->revoker();
        $person = $this->callers->signedIn();
        $other = $this->callers->signedIn($person['person']);
        $personal = $this->callers->withPersonalToken($person['person']);
        $phone = $this->app->make(BadgeEnrollments::class)->enroll($person['person'], PhoneKey::make()->publicKey(), 'Sample phone');
        $this->assertInstanceOf(BadgeEnrollment::class, $phone);

        $this->callOperation('DELETE', $this->base($person['person']).'/signInSessions', headers: $admin['headers'])->assertStatus(204);

        foreach ([$person, $other] as $browser) {
            $this->assertSame(SignInSessionEnd::EndedByAdmin, $this->stored($browser['session'])->end_reason);
            $this->callOperation('GET', '/api/v1/tokens/current', headers: $browser['headers'])->assertStatus(401);
        }
        $this->assertNotNull((new BadgeEnrollment)->newQuery()->whereKey($phone->id)->value('revoked_at'));
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $personal['headers'])->assertStatus(200);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $admin['headers'])->assertStatus(200);
        $this->assertSame([], $this->announced(HookName::PersonalTokenRevoked));
        $entries = DB::table('audit_entries')->where('record_type', 'signInSession')->whereIn('record_public_id', [$person['session']->public_id, $other['session']->public_id])
            ->where('action', 'updated')->where('operation_id', 'endAllSignInSessions')->get(['actor_person_id', 'operation_id', 'record_public_id'])->all();
        $ended = [];
        foreach ($entries as $entry) {
            $this->assertSame([$admin['person']->public_id, 'endAllSignInSessions'], [$entry->actor_person_id, $entry->operation_id]);
            $ended[(string) $entry->record_public_id] = true;
        }
        $this->assertEqualsCanonicalizing([$person['session']->public_id, $other['session']->public_id], array_keys($ended));
        $this->assertTrailNames($admin['person'], $person['person'], $other['session'], 'endAllSignInSessions', null);
    }

    public function test_an_admin_revokes_a_token_which_is_refused_at_once_and_its_person_is_told(): void
    {
        $admin = $this->revoker();
        $personal = $this->callers->withPersonalToken();

        $this->callOperation('DELETE', $this->base($personal['person']).'/personalTokens/'.$personal['session']->public_id, headers: $admin['headers'])->assertStatus(204);

        $this->assertSame(SignInSessionEnd::Revoked, $this->stored($personal['session'])->end_reason);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $personal['headers'])->assertStatus(401);
        $this->assertSame([['personId' => $personal['person']->public_id, 'personalTokenId' => $personal['session']->public_id, 'byAnother' => true, 'byIntegrationKey' => false]], $this->announced(HookName::PersonalTokenRevoked));
        $this->assertTrailNames($admin['person'], $personal['person'], $personal['session'], 'revokePersonalToken', (string) $personal['session']->name);
    }

    public function test_the_person_with_no_role_revokes_and_ends_their_own_as_before_and_is_not_told(): void
    {
        $person = $this->callers->signedIn();
        $other = $this->callers->signedIn($person['person']);
        $personal = $this->callers->withPersonalToken($person['person']);

        $this->callOperation('GET', $this->base($person['person']).'/personalTokens', headers: $person['headers'])->assertStatus(200)->assertJsonCount(1, 'items');
        $this->callOperation('DELETE', $this->base($person['person']).'/personalTokens/'.$personal['session']->public_id, headers: $person['headers'])->assertStatus(204);
        $this->callOperation('DELETE', $this->base($person['person']).'/signInSessions/'.$other['session']->public_id, headers: $person['headers'])->assertStatus(204);

        $this->assertSame([['personId' => $person['person']->public_id, 'personalTokenId' => $personal['session']->public_id, 'byAnother' => false, 'byIntegrationKey' => false]], $this->announced(HookName::PersonalTokenRevoked));
        $this->assertSame(SignInSessionEnd::EndedByPerson, $this->stored($other['session'])->end_reason);
        $this->callOperation('DELETE', $this->base($person['person']).'/signInSessions', headers: $person['headers'])->assertStatus(204);
        $this->assertSame(SignInSessionEnd::SignedOutEverywhere, $this->stored($person['session'])->end_reason);
    }

    public function test_an_admin_ending_their_own_current_session_through_the_path_signs_out(): void
    {
        $admin = $this->revoker();

        $this->callOperation('DELETE', $this->base($admin['person']).'/signInSessions/'.$admin['session']->public_id, headers: $admin['headers'])->assertStatus(204);

        $this->assertSame(SignInSessionEnd::SignedOut, $this->stored($admin['session'])->end_reason);
    }

    public function test_the_system_admin_the_global_admin_a_key_given_the_permission_and_an_admins_personal_token_may_do_it_all(): void
    {
        $systemAdmin = $this->callers->signedIn()['person'];
        $this->app->make(SystemAdmins::class)->make($systemAdmin);
        $global = $this->admin(apart: [Permission::SystemGlobalAdmin]);
        $key = $this->makeKey($global['headers'], [Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView->value, Permission::MembersPersonalTokenDelete, Permission::MembersPersonalTokenView, Permission::MembersSignInSessionDelete, Permission::MembersSignInSessionView->value], ['expiresAt' => now()->addDay()->utc()->format('Y-m-d\TH:i:s\Z')]);
        $revoker = $this->revoker();
        $callers = [
            'the System admin' => $this->callers->admin($systemAdmin)['headers'],
            'the global admin' => $global['headers'],
            'a key' => $this->withKey($key['key']),
            'an admin\'s personal token' => $this->callers->withPersonalToken($revoker['person'])['headers'],
        ];

        foreach ($callers as $who => $headers) {
            $person = $this->callers->signedIn();
            $personal = $this->callers->withPersonalToken($person['person']);
            $base = $this->base($person['person']);
            $this->callOperation('GET', $base.'/signInSessions', headers: $headers)->assertStatus(200)->assertJsonCount(1, 'items');
            $this->callOperation('GET', $base.'/personalTokens', headers: $headers)->assertStatus(200)->assertJsonCount(1, 'items');
            $this->callOperation('DELETE', $base.'/personalTokens/'.$personal['session']->public_id, headers: $headers)->assertStatus(204);
            $this->callOperation('DELETE', $base.'/signInSessions/'.$person['session']->public_id, headers: $headers)->assertStatus(204);
            $this->assertSame(SignInSessionEnd::EndedByAdmin, $this->stored($person['session'])->end_reason, $who);
            $this->assertSame(SignInSessionEnd::Revoked, $this->stored($personal['session'])->end_reason, $who);
        }
        $entry = DB::table('audit_entries')->where('record_type', 'signInSession')->where('operation_id', 'revokePersonalToken')
            ->where('actor_integration_key_id', $key['id'])->sole();
        $this->assertNull($entry->actor_person_id, 'A key\'s call is recorded under the key.');
        $announced = $this->announced(HookName::PersonalTokenRevoked);
        $this->assertSame([true, true, true, true], array_column($announced, 'byAnother'));
        $this->assertSame([false, false, true, false], array_column($announced, 'byIntegrationKey'));
    }

    public function test_a_payer_a_household_adult_and_a_guardian_with_the_permission_are_answered_not_found_on_all_five(): void
    {
        ['payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->app->make(PersonFixture::class)->household();
        $callers = [
            'a guardian' => [$payer, $minor],
            'a payer' => [$payer, $adult],
            'another adult of the household' => [$adult, $payer],
        ];
        foreach ([$payer, $adult] as $holder) {
            $this->giveRole($holder, [Permission::MembersPersonalTokenDelete, Permission::MembersPersonalTokenView, Permission::MembersSignInSessionDelete, Permission::MembersSignInSessionView]);
        }

        foreach ($callers as $relationship => [$caller, $subject]) {
            $headers = $this->callers->admin($caller)['headers'];
            $session = $this->callers->signedIn($subject);
            $personal = $this->callers->withPersonalToken($subject);
            foreach ($this->operationsOn($subject, $session['session'], $personal['session']) as [$method, $path]) {
                $this->callOperation($method, $path, headers: $headers)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
            }
            $this->assertNull($this->stored($session['session'])->ended_at, $relationship);
            $this->assertNull($this->stored($personal['session'])->ended_at, $relationship);
        }
        $this->assertSame([], $this->announced(HookName::PersonalTokenRevoked));
    }

    public function test_an_admins_token_narrowed_to_members_without_the_admin_work_is_refused_for_another_person_and_one_of_everything_is_not(): void
    {
        $admin = $this->revoker();
        $narrowed = $this->callers->withPersonalToken($admin['person'], [TokenScope::MembersRead, TokenScope::MembersChange]);
        $everything = $this->callers->withPersonalToken($admin['person']);
        $person = $this->callers->signedIn();
        $personal = $this->callers->withPersonalToken($person['person']);
        $tokens = $this->base($person['person']).'/personalTokens';

        $this->callOperation('GET', $tokens, headers: $narrowed['headers'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('DELETE', $tokens.'/'.$personal['session']->public_id, headers: $narrowed['headers'])->assertStatus(404);
        $this->assertNull($this->stored($personal['session'])->ended_at);
        $this->callOperation('GET', $this->base($admin['person']).'/personalTokens', headers: $narrowed['headers'])->assertStatus(200)->assertJsonCount(2, 'items');
        $this->callOperation('DELETE', $tokens.'/'.$personal['session']->public_id, headers: $everything['headers'])->assertStatus(204);
    }

    public function test_an_admin_without_the_permission_reaches_none_of_it_and_another_person_is_not_found(): void
    {
        $manager = $this->admin([Area::Members->value => Level::Manage, Area::System->value => Level::Manage]);
        $person = $this->callers->signedIn();
        $personal = $this->callers->withPersonalToken($person['person']);

        foreach ($this->operationsOn($person['person'], $person['session'], $personal['session']) as [$method, $path]) {
            $this->callOperation($method, $path, headers: $manager['headers'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        }
        $this->assertNull($this->stored($person['session'])->ended_at);
        $this->assertNull($this->stored($personal['session'])->ended_at);
    }

    public function test_an_admin_whose_powers_are_not_live_is_asked_for_the_second_factor(): void
    {
        $admin = $this->revoker();
        $notLive = $this->callers->signedIn($admin['person'], secondFactor: false);
        $person = $this->callers->signedIn();
        $personal = $this->callers->withPersonalToken($person['person']);

        foreach ($this->operationsOn($person['person'], $person['session'], $personal['session']) as [$method, $path]) {
            $this->callOperation($method, $path, headers: $notLive['headers'])->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
        }
        $this->assertNull($this->stored($person['session'])->ended_at);
        $this->assertNull($this->stored($personal['session'])->ended_at);
    }

    public function test_another_persons_session_or_token_and_one_already_ended_are_not_found_under_the_path(): void
    {
        $admin = $this->revoker();
        $person = $this->callers->signedIn();
        $stranger = $this->callers->signedIn();
        $strangersToken = $this->callers->withPersonalToken($stranger['person']);
        $revoked = $this->callers->withPersonalToken($person['person']);
        $ended = $this->callers->signedIn($person['person']);
        $base = $this->base($person['person']);
        $this->callOperation('DELETE', $base.'/personalTokens/'.$revoked['session']->public_id, headers: $admin['headers'])->assertStatus(204);
        $this->callOperation('DELETE', $base.'/signInSessions/'.$ended['session']->public_id, headers: $admin['headers'])->assertStatus(204);

        foreach ([
            $base.'/signInSessions/'.$stranger['session']->public_id,
            $base.'/personalTokens/'.$strangersToken['session']->public_id,
            $base.'/personalTokens/'.$revoked['session']->public_id,
            $base.'/signInSessions/'.$ended['session']->public_id,
        ] as $path) {
            $this->callOperation('DELETE', $path, headers: $admin['headers'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        }
        $this->assertNull($this->stored($stranger['session'])->ended_at);
        $this->assertNull($this->stored($strangersToken['session'])->ended_at);
        $this->assertCount(1, $this->announced(HookName::PersonalTokenRevoked));
    }

    public function test_nobody_makes_a_personal_token_for_another_person(): void
    {
        $person = $this->callers->signedIn();
        $before = $this->tokensOf($person['person']);

        foreach ([$this->revoker(), $this->admin(apart: [Permission::SystemGlobalAdmin])] as $admin) {
            $this->callOperation('POST', $this->base($person['person']).'/personalTokens', ['name' => 'Not theirs to make'], $admin['headers'])
                ->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        }
        $this->assertSame($before, $this->tokensOf($person['person']));
    }

    /**
     * An admin signed in with their second factor live, whose role sees people and carries the permission.
     *
     * @return array{personId: string, headers: array<string, string>, session: SignInSession, person: Person}
     */
    private function revoker(): array
    {
        return $this->admin([Area::Members->value => Level::View, Area::System->value => Level::View], [Permission::MembersPersonalTokenDelete, Permission::MembersPersonalTokenView, Permission::MembersSignInSessionDelete, Permission::MembersSignInSessionView]);
    }

    /**
     * Give a person a role of this test's own, every area at none, carrying the permissions apart given.
     *
     * @param  Person  $person  Who holds it.
     * @param  list<Permission>  $apart  The role's permissions apart.
     */
    private function giveRole(Person $person, array $apart): void
    {
        $levels = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = Level::None;
        }
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Role '.$this->ids->next()->value, new AreaLevels($levels), $apart));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($person, $role, null, ActedBy::system()));
    }

    /**
     * The path of a person.
     *
     * @param  Person  $person  The person.
     */
    private function base(Person $person): string
    {
        return '/api/v1/people/'.$person->public_id;
    }

    /**
     * A session read again from the database.
     *
     * @param  SignInSession  $session  The session as the test holds it.
     */
    private function stored(SignInSession $session): SignInSession
    {
        return (new SignInSession)->newQuery()->whereKey($session->id)->firstOrFail();
    }

    /**
     * How many personal tokens a person has.
     *
     * @param  Person  $person  The person.
     */
    private function tokensOf(Person $person): int
    {
        return (new SignInSession)->newQuery()->where('person_id', $person->id)->where('type', 'personalToken')->count();
    }

    /**
     * The ids of the OAuth rows issued under sessions.
     *
     * @param  SignInSession  ...$sessions  The sessions.
     * @return list<string>
     */
    private function oauthIdsOf(SignInSession ...$sessions): array
    {
        $ids = array_map(static fn (SignInSession $session): string => $session->public_id, $sessions);

        /** @var list<string> */
        return array_values(DB::table('oauth_access_tokens')->whereIn('user_id', $ids)->pluck('id')->map(static fn (mixed $id): string => (string) $id)->all());
    }

    /**
     * Assert that an answer holds none of the secrets given.
     *
     * @param  TestResponse<Response>  $response  The answer.
     * @param  list<string>  $secrets  The secrets.
     */
    private function assertNoSecretIn(TestResponse $response, array $secrets): void
    {
        $this->assertNotSame([], $secrets);
        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, (string) $response->getContent());
        }
    }

    /**
     * Assert that the act is in the person's history under the admin, through the trail's own read, with the
     * token's name where the record is a personal token's.
     *
     * @param  Person  $admin  Who acted.
     * @param  Person  $person  Whose history it is.
     * @param  SignInSession  $session  The session or token ended.
     * @param  string  $operationId  The operation.
     * @param  ?string  $name  The token's name, or null for a browser's session.
     */
    private function assertTrailNames(Person $admin, Person $person, SignInSession $session, string $operationId, ?string $name): void
    {
        $reader = $this->admin([Area::Members->value => Level::View, Area::System->value => Level::View]);
        $items = (array) $this->callOperation('GET', '/api/v1/auditEntries?aboutPersonId='.$person->public_id, headers: $reader['headers'])->assertStatus(200)->json('items');
        $found = array_values(array_filter($items, static fn (mixed $item): bool => is_array($item) && ($item['record']['id'] ?? null) === $session->public_id && ($item['operationId'] ?? null) === $operationId));

        $this->assertCount(1, $found);
        $this->assertSame($admin->public_id, $found[0]['actor']['personId'] ?? null);
        $this->assertSame(['type' => 'signInSession', 'id' => $session->public_id, 'name' => $name], ApiTestCase::withoutTags($found[0]['record']));
    }

    /**
     * The five operations on one person's sessions and tokens.
     *
     * @param  Person  $person  The person the path names.
     * @param  SignInSession  $session  One of their browsers' sessions.
     * @param  SignInSession  $personal  One of their personal tokens.
     * @return list<array{0: string, 1: string}>
     */
    private function operationsOn(Person $person, SignInSession $session, SignInSession $personal): array
    {
        $base = $this->base($person);

        return [
            ['GET', $base.'/signInSessions'],
            ['DELETE', $base.'/signInSessions/'.$session->public_id],
            ['GET', $base.'/personalTokens'],
            ['DELETE', $base.'/personalTokens/'.$personal->public_id],
            ['DELETE', $base.'/signInSessions'],
        ];
    }
}
