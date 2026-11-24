<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Contracts\CallerIdentifier;
use App\Contracts\People\SignInAddresses;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use Database\Fixtures\MembershipFixture;
use Illuminate\Support\Facades\DB;
use Tests\Feature\IntegrationKeys\IntegrationKeysTestCase;
use Tests\Support\Api\ScriptedCallerIdentifier;

/**
 * readCurrentToken as the one read of who is calling (docs/design.md R580, API-25, PRM-11): the person's
 * name, sign-in address and the permission keys they hold apart from any record, beside what the token
 * already said; whether the person is a member, in good standing or in grace; for a personal token the
 * person and no key; a key alone and a link's token refused as before; nobody named but the caller; and a cost that does not grow with the person's roles.
 */
final class WhoIsCallingTest extends IntegrationKeysTestCase
{
    /** The read. */
    private const string PATH = '/api/v1/tokens/current';

    public function test_a_member_with_no_role_reads_their_name_address_and_what_their_standing_gives(): void
    {
        $member = $this->callers->signedIn();
        $lapsedNow = $this->callOperation('GET', self::PATH, headers: $member['headers'])->assertStatus(200);
        $this->app->make(MembershipFixture::class)->inGoodStanding(null, $member['person']);

        $read = $this->callOperation('GET', self::PATH, headers: $member['headers'])->assertStatus(200);

        $lapsedNow->assertJsonPath('permissionsHeld', []);
        $read->assertJsonPath('personId', $member['person']->public_id)
            ->assertJsonPath('personName', $member['person']->display_name)
            ->assertJsonPath('signInAddress', $this->signInAddressOf($member['person']))
            ->assertJsonPath('permissionsHeld', [Permission::MembersWebsiteDirectoryView->value, Permission::AccessToolView->value, Permission::MembersPersonReferralView, Permission::MembersReferralCodeEdit->value]);
        $this->assertNotNull($read->json('signInAddress'));
        $this->assertSame('no-store', $read->headers->get('Cache-Control'));
    }

    public function test_a_person_in_good_standing_or_in_grace_is_a_member_and_one_lapsed_or_with_no_membership_is_not(): void
    {
        $fixture = $this->app->make(MembershipFixture::class);
        $good = $fixture->inGoodStanding();
        $grace = $fixture->inGrace();
        $lapsed = $fixture->lapsed();

        foreach ([[$good, true], [$grace, true], [$lapsed, false]] as [$membership, $member]) {
            $holder = (new Person)->newQuery()->whereKey($membership->person_id)->sole();
            $this->callOperation('GET', self::PATH, headers: $this->callers->signedIn($holder)['headers'])->assertStatus(200)->assertJsonPath('member', $member);
        }
        $this->callOperation('GET', self::PATH, headers: $this->callers->signedIn()['headers'])->assertStatus(200)->assertJsonPath('member', false);
    }

    public function test_a_personal_token_reads_its_persons_own_standing(): void
    {
        $holder = (new Person)->newQuery()->whereKey($this->app->make(MembershipFixture::class)->inGoodStanding()->person_id)->sole();

        $this->callOperation('GET', self::PATH, headers: $this->callers->withPersonalToken($holder)['headers'])->assertStatus(200)
            ->assertJsonPath('member', true)->assertJsonPath('permissionsHeld', $this->callOperation('GET', self::PATH, headers: $this->callers->signedIn($holder)['headers'])->json('permissionsHeld'));
    }

    public function test_an_admin_reads_every_key_their_roles_give_a_limited_one_among_them_as_the_list_of_their_permissions_lists_them(): void
    {
        $admin = $this->admin([Area::Members->value => Level::View]);
        $this->giveSystemAdminLimitedTo($admin['person'], $this->limitedToAList());

        $held = $this->callOperation('GET', self::PATH, headers: $admin['headers'])->assertStatus(200)->json('permissionsHeld');
        $listed = $this->callOperation('GET', '/api/v1/people/'.$admin['personId'].'/permissions?limit=200', headers: $admin['headers'])->assertStatus(200)->json('items');

        $this->assertSame(array_column((array) $listed, 'permission'), $held);
        $this->assertContains(Permission::MembersPersonList->value, $held);
        $this->assertContains(Permission::MessagesBroadcastSend->value, $held, 'A key held only within a limit is held.');
        $this->assertNotContains(Permission::SystemGlobalAdmin->value, $held, 'A limited holding gives nothing of its role that may not be limited.');
        $this->assertNotContains(Permission::MembersSignInOwn->value, $held, 'What a relationship to one record gives is not listed.');
        $order = array_map(static fn (Permission $permission): string => $permission->value, Permission::cases());
        $this->assertSame(array_values(array_intersect($order, $held)), $held, 'In the catalogue\'s order, each once.');
    }

    public function test_with_the_roles_powers_not_live_the_same_keys_are_read_and_said_not_to_count_now(): void
    {
        $admin = $this->admin([Area::Members->value => Level::View]);
        $idle = $this->callers->signedIn($admin['person'], secondFactor: false);

        $live = $this->callOperation('GET', self::PATH, headers: $admin['headers'])->assertStatus(200);
        $notLive = $this->callOperation('GET', self::PATH, headers: $idle['headers'])->assertStatus(200);

        $live->assertJsonPath('rolePowersLive', true);
        $notLive->assertJsonPath('rolePowersLive', false)->assertJsonPath('permissionsHeld', $live->json('permissionsHeld'));
        $this->assertContains(Permission::MembersPersonList->value, (array) $notLive->json('permissionsHeld'));
    }

    public function test_a_personal_token_reads_its_person_and_itself_with_the_keys_its_persons_roles_give(): void
    {
        $admin = $this->admin([Area::Members->value => Level::View]);
        $personal = $this->callers->withPersonalToken($admin['person']);

        $read = $this->callOperation('GET', self::PATH, headers: $personal['headers'])->assertStatus(200);

        $read->assertJsonPath('personId', $admin['personId'])
            ->assertJsonPath('personName', $admin['person']->display_name)
            ->assertJsonPath('signInAddress', $this->signInAddressOf($admin['person']))
            ->assertJsonPath('personalTokenId', $personal['session']->public_id)
            ->assertJsonPath('scopes', ['everything'])
            ->assertJsonPath('permissionsHeld', $this->callOperation('GET', self::PATH, headers: $admin['headers'])->json('permissionsHeld'));
    }

    public function test_a_key_alone_is_refused_and_a_key_beside_a_token_reads_the_person_and_nothing_of_the_key(): void
    {
        $maker = $this->admin(apart: [Permission::SystemCallerAddressState]);
        $key = $this->makeKey($maker['headers'], ['system.callerAddress.state'], ['name' => 'Sample frontend']);
        $member = $this->callers->signedIn();

        $alone = $this->callOperation('GET', self::PATH, headers: $this->withKey($key['key']));
        $beside = $this->callOperation('GET', self::PATH, headers: [...$member['headers'], ...$this->withKey($key['key'])]);

        $alone->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $beside->assertStatus(200)->assertJsonPath('personId', $member['person']->public_id)->assertJsonPath('permissionsHeld', []);
        $this->assertStringNotContainsString($key['id'], (string) $beside->getContent());
        $this->assertStringNotContainsString('Sample frontend', (string) $beside->getContent());
        $this->assertStringNotContainsString('system.callerAddress.state', (string) $beside->getContent());
    }

    public function test_a_links_token_and_a_hand_overs_are_refused_at_the_scope_step(): void
    {
        $person = $this->callers->signedIn()['person'];
        $callers = new ScriptedCallerIdentifier;
        $this->app->instance(CallerIdentifier::class, $callers);
        foreach ([TokenScope::PayLink, TokenScope::HandOver] as $scope) {
            $token = $this->ids->next()->value;
            $callers->accept($token, new Caller(CredentialType::Token, $person->publicId(), $this->ids->next(), [$scope]));

            $this->callOperation('GET', self::PATH, headers: ['Authorization' => 'Bearer '.$token])->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        }
    }

    public function test_the_answer_names_nobody_but_the_caller_and_no_role(): void
    {
        $admin = $this->admin([Area::Members->value => Level::View]);
        $other = $this->admin([Area::Members->value => Level::Manage]);

        $read = (string) $this->callOperation('GET', self::PATH, headers: $admin['headers'])->assertStatus(200)->getContent();

        foreach ([$other['personId'], $other['person']->display_name, $admin['role']->public_id, $admin['role']->name, $admin['grant']->public_id] as $absent) {
            $this->assertStringNotContainsString($absent, $read);
        }
        $this->assertSame(['etag', 'personId', 'personName', 'signInAddress', 'permissionsHeld', 'clientId', 'personalTokenId', 'scopes', 'issuedAt', 'expiresAt', 'signInSessionId', 'factors', 'rolePowersLive', 'rolePowersUntil', 'teaching', 'schedulesClasses', 'onFamilyAccount', 'member', 'hasPhoto', 'photoKeptAt'], array_keys((array) json_decode($read, true)));
    }

    public function test_the_read_makes_as_many_statements_for_twenty_roles_as_for_one(): void
    {
        $admin = $this->admin([Area::Members->value => Level::View]);
        $one = $this->statementsOf($admin['headers']);
        for ($n = 1; $n < 20; $n++) {
            $levels = AreaLevels::everywhere(Level::None)->all();
            $levels[Area::cases()[$n % count(Area::cases())]->value] = Level::View;
            $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Role '.$this->ids->next()->value, new AreaLevels($levels), []));
            $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($admin['person'], $role, null, ActedBy::system()));
        }

        $twenty = $this->statementsOf($admin['headers']);

        $this->assertSame($one, $twenty);
        $this->assertLessThanOrEqual(40, $one, 'The read, with every step of the layer before it, stays a fixed few dozen statements.');
    }

    /**
     * The address a person signs in with, as stored.
     *
     * @param  Person  $person  The person.
     */
    private function signInAddressOf(Person $person): ?string
    {
        return $this->app->make(SignInAddresses::class)->of($person)?->value;
    }

    /**
     * How many statements one read makes, after one read before, so what a first call stamps is not
     * counted.
     *
     * @param  array<string, string>  $headers  The caller's headers.
     */
    private function statementsOf(array $headers): int
    {
        $this->callOperation('GET', self::PATH, headers: $headers)->assertStatus(200);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->callOperation('GET', self::PATH, headers: $headers)->assertStatus(200);

            return count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }
}
