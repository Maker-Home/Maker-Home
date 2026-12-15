<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Models\Registrations\Registration;
use App\Models\SignIn\SignInSession;
use App\Services\Audit\MigrationWindow;
use App\Services\Permissions\RoleGrantService;
use App\Services\SignIn\PersonalTokenScopes;
use App\Services\SignIn\PersonalTokenScopesColumn;
use App\Services\SignIn\PersonalTokenService;
use App\Support\ActedBy;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Feature\Registrations\RegistrationsTestCase;

/**
 * A personal token its person narrowed as they made it (docs/design.md API-18, API-24, PRM-11): each entry
 * of the choice reaches the operations of its area that read, or read and change, and nothing beside; an
 * operation only a role gives asks the admin work as well; and the choice is only a ceiling, so the token
 * still does nothing its person cannot do at that call. Everything is the person whole. A neighbour reached
 * by a relationship, an include and a charge made inside another area's operation are held to the choice
 * too. The clock is stopped at noon of the day the test starts.
 */
final class PersonalTokenChoiceTest extends RegistrationsTestCase
{
    /** The tests of the website directory's operations, skipped while it is switched off until its form is decided again (DIR-1 to DIR-5). */
    private const array SWITCHED_OFF = ['test_the_directory_search_held_in_good_standing_works_with_reading_members_and_the_person_lists_it_held'];

    #[\Override]
    protected function setUp(): void
    {
        if (in_array($this->name(), self::SWITCHED_OFF, true)) {
            $this->markTestSkipped('The website directory is switched off until its form is decided again (DIR-1 to DIR-5).');
        }
        parent::setUp();
    }

    public function test_a_reading_entry_reads_its_area_and_is_refused_a_change_and_a_neighbours_area_with_words_that_say_which(): void
    {
        $member = $this->member();
        $read = $this->tokenOf($member, [TokenScope::MembersRead]);
        $change = $this->tokenOf($member, [TokenScope::MembersChange]);
        $path = '/api/v1/people/'.$member->public_id;

        $this->callOperation('GET', $path, headers: $read)->assertStatus(200)->assertJsonPath('id', $member->public_id);
        $this->callOperation('PATCH', $path, ['phone' => '+1 555 020 0101'], $this->withTagOf($path, $read))->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes')
            ->assertJsonPath('error.message', 'This token was not given Members: read and change. Make a new token that includes it.')
            ->assertJsonPath('error.devMessage', "The token's scopes do not include membersChange, which this operation needs (API-24).");
        $this->callOperation('GET', $path.'/registrations', headers: $read)->assertStatus(403)
            ->assertJsonPath('error.message', 'This token was not given Events: read. Make a new token that includes it.');
        $this->assertNotSame('+1 555 020 0101', $this->callOperation('GET', $path, headers: $read)->json('phone'), 'A refused change changes nothing.');

        $this->callOperation('GET', $path, headers: $change)->assertStatus(200);
        $this->callOperation('PATCH', $path, ['phone' => '+1 555 020 0102'], $this->withTagOf($path, $change))->assertStatus(200)->assertJsonPath('phone', '+1 555 020 0102');
    }

    public function test_events_change_registers_for_a_priced_class_and_pays_only_with_money_change_and_money_read_never_pays(): void
    {
        $member = $this->member();
        $path = '/api/v1/people/'.$member->public_id.'/registrations';
        $session = $this->membersClass(seats: 3, price: 2500);
        $free = $this->membersClass(seats: 3, price: 0);

        foreach ([[TokenScope::EventsChange], [TokenScope::EventsChange, TokenScope::MoneyRead]] as $chosen) {
            $this->callOperation('POST', $path, ['sessionId' => $session->public_id, ...$this->shownTotal($session, $member)], [...$this->tokenOf($member, $chosen), 'Idempotency-Key' => 'register-'.$this->unknownId()->value])
                ->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes')
                ->assertJsonPath('error.message', 'This token was not given Money: read and change. Make a new token that includes it.');
        }
        $this->assertSame(0, $this->stored(Registration::class)->where('person_id', $member->id)->count(), 'A refused registration leaves nothing.');
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $member->id)->count());
        $sessions = $this->tokenOf($member, [TokenScope::EventsChange]);
        $this->callOperation('POST', $path, ['sessionId' => $free->public_id], [...$sessions, 'Idempotency-Key' => 'register-'.$this->unknownId()->value])->assertStatus(201);
        $this->callOperation('GET', $path, headers: $sessions)->assertStatus(200)->assertJsonCount(1, 'items');

        $paying = $this->tokenOf($member, [TokenScope::MoneyChange, TokenScope::EventsChange]);
        $this->callOperation('POST', $path, ['sessionId' => $session->public_id, ...$this->shownTotal($session, $member)], [...$paying, 'Idempotency-Key' => 'register-'.$this->unknownId()->value])
            ->assertStatus(201)->assertJsonPath('charge.amount.amount', 2500);
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $member->id)->count());
    }

    public function test_everything_is_its_person_whole_and_is_what_a_token_made_with_no_choice_carries(): void
    {
        $member = $this->member();
        [, $browser] = $this->signedIn(person: $member);
        $made = $this->callOperation('POST', '/api/v1/people/'.$member->public_id.'/personalTokens', ['name' => 'Whole'], $browser)->assertStatus(201)
            ->assertJsonPath('personalToken.scopes', ['everything']);
        $whole = ['Authorization' => 'Bearer '.$made->json('token')];
        $session = $this->membersClass(seats: 3, price: 2500);

        $this->callOperation('PATCH', '/api/v1/people/'.$member->public_id, ['phone' => '+1 555 020 0103'], $this->withTagOf('/api/v1/people/'.$member->public_id, $whole))->assertStatus(200);
        $this->callOperation('POST', '/api/v1/people/'.$member->public_id.'/registrations', ['sessionId' => $session->public_id, ...$this->shownTotal($session, $member)], [...$whole, 'Idempotency-Key' => 'register-'.$this->unknownId()->value])->assertStatus(201);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $whole)->assertStatus(200)->assertJsonPath('scopes', ['everything']);
        $this->assertSame(['everything'], json_decode((string) DB::table('sign_in_sessions')->where('public_id', $made->json('personalToken.id'))->value('scopes'), true));
    }

    public function test_a_roles_operation_needs_the_admin_work_and_without_it_another_persons_record_is_refused_as_nobody(): void
    {
        $admin = $this->admin([Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        $other = $this->people->withSignIn();
        $area = $this->tokenOf($admin, [TokenScope::MembersRead]);
        $roles = $this->tokenOf($admin, [TokenScope::MembersRead, TokenScope::RolePowers]);
        $powersAlone = $this->tokenOf($admin, [TokenScope::RolePowers]);

        $this->callOperation('GET', '/api/v1/people', headers: $area)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes')
            ->assertJsonPath('error.message', 'This token was not given your admin work. Make a new token that includes it.')
            ->assertJsonPath('error.devMessage', "The token's scopes do not include rolePowers, which this operation needs beside membersRead (API-24).");
        $unknown = $this->callOperation('GET', '/api/v1/people/'.$this->unknownId()->value, headers: $area)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame($unknown->getContent(), $this->callOperation('GET', '/api/v1/people/'.$other->public_id, headers: $area)->assertStatus(403)->getContent(), 'Another person reached only by a role is answered as nobody.');
        $this->callOperation('GET', '/api/v1/people/'.$admin->public_id, headers: $area)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $area)->assertStatus(200)->assertJsonPath('grantedPermissions', [])->assertJsonPath('scopes', ['membersRead']);

        $this->callOperation('GET', '/api/v1/people', headers: $powersAlone)->assertStatus(403)->assertJsonPath('error.message', 'This token was not given Members: read. Make a new token that includes it.');
        $this->callOperation('GET', '/api/v1/people', headers: $roles)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/people/'.$other->public_id, headers: $roles)->assertStatus(200)->assertJsonPath('id', $other->public_id);
        $held = (array) $this->callOperation('GET', '/api/v1/tokens/current', headers: $roles)->assertStatus(200)->json('grantedPermissions');
        $this->assertContains(Permission::MembersPersonListView->value, $held);
        $this->assertSame([], array_values(array_filter($held, static fn (string $key): bool => Permission::from($key)->area()->value !== 'members')), 'Only the area it was given.');
    }

    public function test_the_admin_work_still_asks_a_second_factor_set_up_and_the_ceiling_follows_the_role_ended_and_given_back(): void
    {
        $noFactor = $this->people->withSignIn();
        $this->grantPermissionsTo($noFactor, [Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView]);
        $this->callOperation('GET', '/api/v1/people', headers: $this->tokenOf($noFactor, [TokenScope::MembersRead, TokenScope::RolePowers]))->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');

        $admin = $this->admin([Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView]);
        $token = $this->tokenOf($admin, [TokenScope::MembersRead, TokenScope::RolePowers]);
        $this->callOperation('GET', '/api/v1/people', headers: $token)->assertStatus(200);
        $grant = $this->stored(RoleGrant::class)->where('person_id', $admin->id)->sole();

        $this->assertTrue($this->app->make(RoleGrantService::class)->end($grant, ActedBy::system()));

        $this->callOperation('GET', '/api/v1/people', headers: $token)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->grantRole($admin, (new Role)->newQuery()->whereKey($grant->role_id)->sole(), null, ActedBy::system()));
        $this->callOperation('GET', '/api/v1/people', headers: $token)->assertStatus(200);
    }

    public function test_a_guardians_token_narrowed_to_reading_members_reads_the_childs_record_and_does_not_change_it(): void
    {
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor();
        $read = $this->tokenOf($guardian, [TokenScope::MembersRead]);
        $change = $this->tokenOf($guardian, [TokenScope::MembersChange]);
        $path = '/api/v1/people/'.$minor->public_id;

        $this->callOperation('GET', $path, headers: $read)->assertStatus(200)->assertJsonPath('id', $minor->public_id);
        $this->callOperation('PATCH', $path, ['phone' => '+1 555 020 0104'], $this->withTagOf($path, $read))->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('PATCH', $path, ['phone' => '+1 555 020 0105'], $this->withTagOf($path, $change))->assertStatus(200);
    }

    public function test_an_include_of_an_area_not_given_is_left_out_and_given_with_its_area(): void
    {
        $member = $this->member();
        $path = '/api/v1/people/'.$member->public_id.'?include=messages,agreements,identityChecks,accessCards,certificationHoldings';

        $members = $this->callOperation('GET', $path, headers: $this->tokenOf($member, [TokenScope::MembersRead]))->assertStatus(200);
        $both = $this->callOperation('GET', $path, headers: $this->tokenOf($member, [TokenScope::MembersRead, TokenScope::CertificationsRead, TokenScope::MessagesRead, TokenScope::AccessRead, TokenScope::EventsRead]))->assertStatus(200);
        $whole = $this->callOperation('GET', $path, headers: $this->tokenOf($member, [TokenScope::Everything]))->assertStatus(200);

        $this->assertNotContains('certificationHoldings', $members->json('includable'));
        $this->assertNotContains('messages', $members->json('includable'));
        $this->assertArrayNotHasKey('messages', (array) $members->json('included'));
        $this->assertContains('agreements', $members->json('includable'));
        $this->assertContains('certificationHoldings', $both->json('includable'));
        $this->assertContains('messages', $both->json('includable'));
        $this->assertSame($whole->json('includable'), $both->json('includable'), 'Given every area its includes ask, it is given what the person is.');
    }

    public function test_a_token_of_one_entry_reads_and_revokes_itself_and_is_shut_out_of_the_closed_operations(): void
    {
        $member = $this->member();
        $made = $this->callers->withPersonalToken($member, [TokenScope::EventsRead]);

        $this->callOperation('GET', '/api/v1/tokens/current', headers: $made['headers'])->assertStatus(200)->assertJsonPath('scopes', ['eventsRead'])
            ->assertJsonPath('personalTokenId', $made['session']->public_id);
        $this->callOperation('POST', '/api/v1/people/'.$member->public_id.'/personalTokens', ['name' => 'Another'], $made['headers'])->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('DELETE', '/api/v1/tokens/current', headers: $made['headers'])->assertStatus(204);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $made['headers'])->assertStatus(401);
    }

    public function test_the_directory_search_held_in_good_standing_works_with_reading_members_and_the_person_lists_it_held(): void
    {
        $member = $this->member();
        $read = $this->tokenOf($member, [TokenScope::MembersRead]);

        $this->callOperation('GET', '/api/v1/websiteDirectoryListings?words=Sample', headers: $read)->assertStatus(200);
        $this->assertContains(Permission::from('members.websiteDirectory.view')->value, $this->callOperation('GET', '/api/v1/tokens/current', headers: $read)->assertStatus(200)->json('grantedPermissions'));
        $this->assertNotContains(Permission::from('members.websiteDirectory.view')->value, $this->callOperation('GET', '/api/v1/tokens/current', headers: $this->tokenOf($member, [TokenScope::EventsRead]))->json('grantedPermissions'));
    }

    public function test_making_a_token_keeps_the_choice_in_the_catalogues_order_and_refuses_what_the_person_could_not_use_saying_which(): void
    {
        $member = $this->member();
        [, $browser] = $this->signedIn(person: $member);
        $path = '/api/v1/people/'.$member->public_id.'/personalTokens';
        $before = $this->stored(SignInSession::class)->where('person_id', $member->id)->count();

        $this->callOperation('POST', $path, ['name' => 'No', 'scopes' => ['certificationsChange']], $browser)->assertStatus(422)->assertJsonPath('error.code', 'permissionNotHeld')
            ->assertJsonPath('error.message', 'You can\'t give a token Certifications: read and change, because you can\'t change certifications yourself.')
            ->assertJsonPath('error.fields.scopes', 'You can\'t give a token Certifications: read and change, because you can\'t change certifications yourself.');
        $this->callOperation('POST', $path, ['name' => 'No', 'scopes' => ['eventsRead', 'rolePowers']], $browser)->assertStatus(422)
            ->assertJsonPath('error.message', 'You can\'t give a token admin work, because you hold no role.');
        $this->callOperation('POST', $path, ['name' => 'No', 'scopes' => ['everything', 'eventsRead']], $browser)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')
            ->assertJsonPath('error.fields.scopes', 'Everything you can do stands alone.');
        foreach ([[], ['unknownScope'], ['payLink'], ['eventsRead', 'eventsRead']] as $sent) {
            $this->callOperation('POST', $path, ['name' => 'No', 'scopes' => $sent], $browser)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        }
        $this->assertSame($before, $this->stored(SignInSession::class)->where('person_id', $member->id)->count(), 'Nothing refused makes a token.');

        $made = $this->callOperation('POST', $path, ['name' => 'Calendar', 'scopes' => ['eventsRead', 'membersRead', 'membersChange']], $browser)->assertStatus(201)
            ->assertJsonPath('personalToken.scopes', ['membersChange', 'eventsRead']);
        $this->callOperation('GET', $path, headers: $browser)->assertStatus(200)->assertJsonPath('items.0.id', $made->json('personalToken.id'))->assertJsonPath('items.0.scopes', ['membersChange', 'eventsRead']);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: ['Authorization' => 'Bearer '.$made->json('token')])->assertStatus(200)->assertJsonPath('scopes', ['membersChange', 'eventsRead']);
    }

    public function test_the_list_of_what_may_be_chosen_says_what_this_person_could_use_now_and_another_person_is_answered_as_nobody(): void
    {
        $member = $this->member();
        [, $browser] = $this->signedIn(person: $member);
        $admin = $this->admin([Permission::CertificationsCertificationHoldingCreate]);
        [, $asAdmin] = $this->signedIn(person: $admin);

        $list = $this->callOperation('GET', '/api/v1/people/'.$member->public_id.'/personalTokenScopes', headers: $browser)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
        $usable = array_column((array) $list->json('items'), 'usable', 'scope');
        $this->assertSame('everything', $list->json('items.0.scope'));
        $this->assertCount(18, $usable);
        $this->assertTrue($usable['everything'] && $usable['membersRead'] && $usable['membersChange'] && $usable['eventsChange'] && $usable['moneyChange']);
        $this->assertFalse($usable['certificationsChange'] || $usable['rolePowers']);
        $this->assertSame(['scope' => 'moneyRead', 'area' => 'money', 'changes' => false], ApiTestCase::withoutTags(array_intersect_key((array) $list->json('items.3'), ['scope' => 0, 'area' => 0, 'changes' => 0])));
        $this->assertNotSame('', $list->json('items.3.meaning'));
        $theirs = array_column((array) $this->callOperation('GET', '/api/v1/people/'.$admin->public_id.'/personalTokenScopes', headers: $asAdmin)->assertStatus(200)->json('items'), 'usable', 'scope');
        $this->assertTrue($theirs['certificationsChange'] && $theirs['rolePowers']);

        $unknown = $this->callOperation('GET', '/api/v1/people/'.$this->unknownId()->value.'/personalTokenScopes', headers: $browser)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame($unknown->getContent(), $this->callOperation('GET', '/api/v1/people/'.$admin->public_id.'/personalTokenScopes', headers: $browser)->assertStatus(403)->getContent());
    }

    public function test_a_token_whose_record_keeps_no_choice_is_everything_and_the_tokens_own_copy_altered_or_stale_loses_to_the_record(): void
    {
        $member = $this->member();
        $before = $this->callers->withPersonalToken($member);
        $this->keepScopes($before['session'], null);
        $this->callOperation('PATCH', '/api/v1/people/'.$member->public_id, ['phone' => '+1 555 020 0106'], $this->withTagOf('/api/v1/people/'.$member->public_id, $before['headers']))->assertStatus(200);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $before['headers'])->assertStatus(200)->assertJsonPath('scopes', ['everything']);

        $narrowed = $this->callers->withPersonalToken($member, [TokenScope::MembersRead]);
        $widened = $narrowed['session']->createToken('Altered', [TokenScope::Everything->value])->accessToken;
        $this->callOperation('GET', '/api/v1/tokens/current', headers: ['Authorization' => 'Bearer '.$widened])->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->keepScopes($narrowed['session'], ['membersChange']);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $narrowed['headers'])->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
    }

    public function test_while_its_migration_is_pending_a_token_is_made_and_used_as_everything_and_a_narrowed_one_is_refused(): void
    {
        $member = $this->member();
        [, $browser] = $this->signedIn(person: $member);
        $path = '/api/v1/people/'.$member->public_id.'/personalTokens';
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE sign_in_sessions DROP COLUMN scopes');
            });
            $this->swap(PersonalTokenScopesColumn::class, new PersonalTokenScopesColumn($this->app->make(ConnectionResolverInterface::class)));
            $this->app->forgetInstance(PersonalTokenService::class);
            $this->app->forgetInstance(PersonalTokenScopes::class);

            $this->callOperation('POST', $path, ['name' => 'Narrow', 'scopes' => ['eventsRead']], $browser)->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
            $made = $this->callOperation('POST', $path, ['name' => 'Whole'], $browser)->assertStatus(201)->assertJsonPath('personalToken.scopes', ['everything']);
            $this->callOperation('GET', '/api/v1/tokens/current', headers: ['Authorization' => 'Bearer '.$made->json('token')])->assertStatus(200)->assertJsonPath('scopes', ['everything']);
            $this->callOperation('GET', $path, headers: $browser)->assertStatus(200)->assertJsonPath('items.0.scopes', ['everything']);
        } finally {
            DB::rollBack();
        }
    }

    public function test_what_a_narrowed_token_does_is_recorded_with_its_scopes(): void
    {
        $member = $this->member();
        $made = $this->callers->withPersonalToken($member, [TokenScope::MembersChange, TokenScope::EventsRead]);

        $this->callOperation('PATCH', '/api/v1/people/'.$member->public_id, ['phone' => '+1 555 020 0107'], $this->withTagOf('/api/v1/people/'.$member->public_id, $made['headers']))->assertStatus(200);

        $this->assertSame(['membersChange eventsRead'], DB::table('audit_entries')->where('sign_in_session_id', $made['session']->public_id)->distinct()->pluck('credential_scope')->all());
    }

    /**
     * Keep other scopes on a token's record than it was made with, through the record's audit path, as a
     * token made before the choice was kept, or a record changed under its token, would have.
     *
     * @param  SignInSession  $session  The token's session.
     * @param  ?list<string>  $scopes  What the record keeps; null for none.
     */
    private function keepScopes(SignInSession $session, ?array $scopes): void
    {
        $kept = (new SignInSession)->newQuery()->whereKey($session->id)->sole();
        $kept->scopes = $scopes;
        DB::transaction(static fn (): bool => $kept->save());
    }

    /**
     * The header of a personal token made for a person now, with what it may do.
     *
     * @param  Person  $person  Whose it is.
     * @param  list<TokenScope>  $scopes  What it may do, as kept.
     * @return array<string, string>
     */
    private function tokenOf(Person $person, array $scopes): array
    {
        return $this->callers->withPersonalToken($person, $scopes)['headers'];
    }

    /**
     * A person who holds a role of this test's own giving the permissions, with a second factor set up, so a
     * personal token of theirs has the role's powers live.
     *
     * @param  list<Permission>  $permissions  What the role gives.
     */
    private function admin(array $permissions): Person
    {
        $person = $this->people->withSignIn();
        $this->callers->signedIn($person);
        $this->grantPermissionsTo($person, $permissions);

        return $person;
    }
}
