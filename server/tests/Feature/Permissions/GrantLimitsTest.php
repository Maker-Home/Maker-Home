<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\Authorizer;
use App\Contracts\People\PersonMerger;
use App\Contracts\Permissions\RolePowers;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\RateLimit;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\GrantsMemo;
use App\Services\Permissions\PermissionFunction;
use App\Services\Permissions\RoleGrantReader;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RolesReferenceHolder;
use App\Support\ActedBy;
use App\Support\Api\OperationDeclarations;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\PeopleSets\PeopleSets;
use App\Support\Permissions\GrantLimit;
use App\Support\Permissions\GrantLimitRecords;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route as Routes;
use PHPUnit\Framework\Attributes\Group;
use Tests\ApiTestCase;
use Tests\Support\Api\Broadcasts\ReadSampleBroadcastStatus;
use Tests\Support\Permissions\SentToLists;
use Tests\Support\Permissions\SwitchedRolePowers;

/**
 * A holding of a role limited to one record (docs/design.md PRM-5, MSG-7): what the permission function
 * gives under the limit and outside it, that what a person holds everywhere keeps it apart, how it
 * is given, changed and listed through the operations, and that a merge never folds two limits into one.
 * The type of record is a mailing list, whose part is not built yet, so the lists are named by ids this
 * test says are there.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class GrantLimitsTest extends PermissionsTestCase
{
    /** What a role that sends broadcasts holds: the sending, which may be limited to a mailing list, and the reading, which may not. */
    private const array SENDER = [Permission::MessagesBroadcastSend, Permission::MessagesBroadcastView];

    /** @var list<string> */
    private array $lists = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->lists = [$this->ids->next()->value, $this->ids->next()->value];
        $records = new GrantLimitRecords;
        $records->add(HoldingLimitType::MailingList, fn (string $recordId): bool => in_array($recordId, $this->lists, true));
        $this->swap(GrantLimitRecords::class, $records);
        foreach ([RoleGrantService::class, RolesReferenceHolder::class] as $service) {
            $this->app->forgetInstance($service);
        }
    }

    public function test_a_holder_limited_to_one_list_sends_to_that_list_and_not_to_another(): void
    {
        $person = $this->person();
        $this->grantLimited($person, $this->sender(), $this->lists[0]);
        $caller = $this->callerOf($person);
        $answers = $this->getAuthorizer();

        $this->assertTrue($answers->checkOperation($caller, Permission::MessagesBroadcastSend), 'The operation is open to the holder; each broadcast decides.');
        $this->assertTrue($answers->checkRecord($caller, Permission::MessagesBroadcastSend, new SentToLists([$this->lists[0]])));
        $outside = $answers->checkRecord($caller, Permission::MessagesBroadcastSend, new SentToLists([$this->lists[1]]));
        $this->assertRefused('permissionMissing', $outside, 'A record under none of the limits is no person\'s: the holder lacks only the permission there.');
        $this->assertInstanceOf(Refusal::class, $outside);
        $this->assertSame(Permission::MessagesBroadcastSend, $outside->permission, 'The refusal names the permission missing.');
        $this->assertRefused('permissionMissing', $answers->checkRecord($caller, Permission::MessagesBroadcastSend, new SentToLists([$this->lists[0], $this->lists[1]])), 'A broadcast to two lists is not under one list\'s limit.');
        $this->assertRefused('permissionMissing', $answers->checkAllRecords($caller, Permission::MessagesBroadcastSend), 'A limited holding never gives a permission for every record.');
        $this->assertRefused('permissionMissing', $answers->checkRecord($caller, Permission::MessagesBroadcastSend, new \stdClass), 'A record that answers no limit is under none, and may be a person\'s.');
        $this->assertRefused('permissionMissing', $answers->checkOperation($caller, Permission::MessagesBroadcastView), 'A limited holding gives nothing of its role that may not be limited.');
        $this->assertRefused('permissionMissing', $answers->checkAllRecords($caller, Permission::MessagesBroadcastView));
    }

    public function test_two_limits_together_cover_a_broadcast_to_both_lists(): void
    {
        $person = $this->person();
        $this->grantLimited($person, $this->sender(), $this->lists[0]);
        $this->grantLimited($person, $this->sender(), $this->lists[1]);
        $caller = $this->callerOf($person);
        $answers = $this->getAuthorizer();

        $this->assertTrue($answers->checkRecord($caller, Permission::MessagesBroadcastSend, new SentToLists([$this->lists[0], $this->lists[1]])), 'The record is asked once with every limit the caller holds.');
        $this->assertRefused('permissionMissing', $answers->checkRecord($caller, Permission::MessagesBroadcastSend, new SentToLists([$this->lists[0], $this->ids->next()->value])));
    }

    public function test_a_use_under_one_limit_stamps_that_holding_and_leaves_the_other_unused(): void
    {
        $person = $this->person();
        $role = $this->sender();
        $first = $this->grantLimited($person, $role, $this->lists[0]);
        $second = $this->grantLimited($person, $role, $this->lists[1]);

        $this->assertTrue($this->getAuthorizer()->checkRecord($this->callerOf($person), Permission::MessagesBroadcastSend, new SentToLists([$this->lists[0]])));

        $this->assertSame(1, DB::table('role_grant_uses')->where('role_grant_id', $first->id)->count(), 'The holding that gave it is stamped.');
        $this->assertSame(0, DB::table('role_grant_uses')->where('role_grant_id', $second->id)->count(), 'The holding under the other limit is not.');
    }

    public function test_a_limited_holding_gives_only_its_limited_permissions_and_never_counts_as_the_role_held(): void
    {
        $role = $this->role([...self::SENDER, Permission::MembersPersonListView, Permission::MembersPersonView]);
        $person = $this->person();
        $this->grantLimited($person, $role, $this->lists[0]);
        $caller = $this->callerOf($person);
        $answers = $this->getAuthorizer();

        $this->assertRefused('permissionMissing', $answers->checkOperation($caller, Permission::MembersPersonListView), 'The role\'s permission in another area gives nothing through a limited holding.');
        $this->assertRefused('permissionMissing', $answers->checkAllRecords($caller, Permission::MembersPersonView));
        $this->assertTrue($answers->checkRecord($caller, Permission::MessagesBroadcastSend, new SentToLists([$this->lists[0]])));
        $this->assertSame([], $this->app->make(PeopleSets::class)->people(new PeopleSetChoice(PeopleSetKey::RoleHolders, $role->public_id)), 'The holders of the role are those who hold it with no limit.');

        $items = (array) $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/permissions?limit=200', headers: $this->signedIn($person))->assertStatus(200)->json('items');
        $this->assertSame([Permission::MessagesBroadcastSend->value], array_column($items, 'permission'), 'A screen that reads the list lights nothing beyond the limited permissions.');

        $other = $this->person();
        $this->grantRoleTo($other, $role);
        $this->assertTrue($this->getAuthorizer()->checkAllRecords($this->callerOf($other), Permission::MembersPersonListView), 'The same role held with no limit gives all of it.');
    }

    #[Group('slow')]
    public function test_a_system_admin_role_held_with_a_limit_is_no_system_admin(): void
    {
        $role = $this->role([...self::SENDER, Permission::SystemGlobalAdmin]);
        $person = $this->person();
        $this->grantLimited($person, $role, $this->lists[0]);
        $this->assertRefused('permissionMissing', $this->getAuthorizer()->checkAllRecords($this->callerOf($person), Permission::SystemGlobalAdmin));
        $admin = $this->admin();
        $this->withOnlyAdmin($admin, function () use ($admin): void {
            $holdings = $this->app->make(RoleGrantReader::class);

            $this->assertSame([$admin->id], $holdings->lastingSystemAdmins(), 'A limited holding is never one who keeps the system run.');
            $grant = $this->stored(RoleGrant::class)->where('person_id', $admin->id)->whereNull('ends_at')->firstOrFail();
            $refused = $this->asSomeone(fn (): true|Refusal => $this->app->make(RoleGrantService::class)->end($grant, ActedBy::system()));
            $this->assertRefused('lastSystemAdmin', $refused, 'Ending the last working system admin is refused beside a limited holding of the role.');
        });
    }

    #[Group('slow')]
    public function test_a_holding_of_a_dead_type_is_not_a_holder_of_its_role_nor_a_lasting_system_admin(): void
    {
        $role = $this->role([...self::SENDER, Permission::SystemGlobalAdmin]);
        $admin = $this->admin();
        $this->withOnlyAdmin($admin, function () use ($role, $admin): void {
            $person = $this->person();
            $grant = $this->grantLimited($person, $role, $this->lists[0]);
            // A type renamed in the code after the holding was stored: the services never write one.
            $this->asSomeone(function () use ($grant): void {
                $grant->limit_type = 'retiredType';
                $grant->save();
            });
            $this->app->make(GrantsMemo::class)->forget();

            $this->assertSame([$admin->id], $this->app->make(RoleGrantReader::class)->lastingSystemAdmins());
            $this->assertSame([], $this->app->make(PeopleSets::class)->people(new PeopleSetChoice(PeopleSetKey::RoleHolders, $role->public_id)));
            $held = $this->stored(RoleGrant::class)->where('person_id', $admin->id)->whereNull('ends_at')->firstOrFail();
            $this->assertRefused('lastSystemAdmin', $this->asSomeone(fn (): true|Refusal => $this->app->make(RoleGrantService::class)->end($held, ActedBy::system())));
        });
    }

    public function test_a_path_that_names_no_record_refuses_a_limited_holder_unless_the_operation_asks_each_record(): void
    {
        // A sample route takes its area from its controller's folder: this sample controller is in a folder of
        // the broadcasts, so the route's key is a key of Messages.
        Routes::prefix('api/v1')->middleware(OperationDeclarations::GROUP)->group(static function (): void {
            $declared = static fn (string $permission): array => [$permission, RateLimit::using(RateLimitClass::SignedInMember), CheckReauthentication::using(Reauthentication::None), CheckScope::using(TokenScope::Everything)];
            Routes::post('/sampleBroadcasts/send', ReadSampleBroadcastStatus::class)->middleware($declared(CheckPermission::byPath(resource: 'broadcast')));
            Routes::post('/sampleBroadcastsAskingEach/send', ReadSampleBroadcastStatus::class)->middleware($declared(CheckPermission::byPath(resource: 'broadcast', eachRecord: true)));
        });
        $limited = $this->person();
        $this->grantLimited($limited, $this->sender(), $this->lists[0]);
        $whole = $this->person();
        $this->grantRoleTo($whole, $this->sender());

        $this->callOperation('POST', '/api/v1/sampleBroadcasts/send', headers: $this->signedIn($limited))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::MessagesBroadcastSend->value);
        $this->callOperation('POST', '/api/v1/sampleBroadcasts/send', headers: $this->signedIn($whole))->assertStatus(200);
        $this->callOperation('POST', '/api/v1/sampleBroadcastsAskingEach/send', headers: $this->signedIn($limited))->assertStatus(200);
    }

    public function test_a_limited_holding_kept_apart_from_a_holding_with_no_limit_and_from_another_person(): void
    {
        $person = $this->person();
        $role = $this->sender();
        $this->grantLimited($person, $role, $this->lists[0]);
        $other = $this->person();
        $answers = $this->getAuthorizer();

        $this->assertRefused('permissionMissing', $answers->checkOperation($this->callerOf($other), Permission::MessagesBroadcastSend));
        $this->assertRefused('permissionMissing', $answers->checkRecord($this->callerOf($other), Permission::MessagesBroadcastSend, new SentToLists([$this->lists[0]])));
        $this->assertSame([], $this->app->make(RoleGrantReader::class)->of($person->id)->listRolesGranting(Permission::MessagesBroadcastSend), 'A limited holding is not merged into what the person holds everywhere.');

        $this->grantRoleTo($person, $this->sender());
        $this->assertTrue($answers->checkAllRecords($this->callerOf($person), Permission::MessagesBroadcastSend), 'A holding with no limit gives it everywhere.');
        $this->assertTrue($answers->checkRecord($this->callerOf($person), Permission::MessagesBroadcastSend, new SentToLists([$this->lists[1]])));
    }

    public function test_a_limited_holding_asks_for_the_second_factor_as_any_role_does(): void
    {
        $powers = new SwitchedRolePowers;
        $this->swap(RolePowers::class, $powers);
        $answers = $this->getAuthorizer();
        $person = $this->person();
        $this->grantLimited($person, $this->sender(), $this->lists[0]);
        $caller = $this->callerOf($person);

        $powers->live = false;
        $this->assertRefused('secondFactorNeeded', $answers->checkOperation($caller, Permission::MessagesBroadcastSend));
        $this->assertRefused('secondFactorNeeded', $answers->checkRecord($caller, Permission::MessagesBroadcastSend, new SentToLists([$this->lists[0]])));
        $powers->live = true;
        $this->assertTrue($answers->checkRecord($caller, Permission::MessagesBroadcastSend, new SentToLists([$this->lists[0]])));
    }

    public function test_a_holding_of_a_type_the_catalogue_no_longer_holds_gives_nothing(): void
    {
        $person = $this->person();
        $grant = $this->grantLimited($person, $this->sender(), $this->lists[0]);
        $caller = $this->callerOf($person);
        DB::beginTransaction();
        try {
            // A type renamed in the code after the holding was stored: the services never write one, so the
            // row is written as it would stand, to prove the holding gives nothing.
            $this->asSomeone(function () use ($grant): void {
                $grant->limit_type = 'retiredType';
                $grant->save();
            });
            $this->app->make(GrantsMemo::class)->forget();

            $this->assertRefused('permissionMissing', $this->getAuthorizer()->checkOperation($caller, Permission::MessagesBroadcastView), 'Not even the role\'s permissions that are never limited: a rename never widens a holding.');
            $this->assertRefused('permissionMissing', $this->getAuthorizer()->checkRecord($caller, Permission::MessagesBroadcastSend, new SentToLists([$this->lists[0]])), 'A holding of a dead type gives nothing, not even under its old limit.');
        } finally {
            DB::rollBack();
            $this->app->make(GrantsMemo::class)->forget();
        }
    }

    public function test_give_role_takes_a_limit_answers_it_and_the_person_s_permissions_name_it(): void
    {
        $as = $this->signedIn($this->admin());
        $person = $this->person();
        $role = $this->sender();
        $path = '/api/v1/people/'.$person->public_id.'/roleGrants';
        $limit = ['type' => 'mailingList', 'recordId' => $this->lists[0]];

        $given = $this->callOperation('POST', $path, ['roleId' => $role->public_id, 'limit' => $limit], $as)->assertStatus(201)->assertJsonPath('limit', $limit);
        $this->callOperation('POST', $path, ['roleId' => $role->public_id, 'limit' => $limit], $as)->assertStatus(201)->assertJsonPath('id', $given->json('id'));
        $second = $this->callOperation('POST', $path, ['roleId' => $role->public_id, 'limit' => ['type' => 'mailingList', 'recordId' => $this->lists[1]]], $as)->assertStatus(201);
        $this->assertNotSame($given->json('id'), $second->json('id'), 'One role is held under two limits as two holdings.');

        $items = (array) $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/permissions?limit=200', headers: $this->signedIn($person))->assertStatus(200)->json('items');
        $byKey = array_column($items, null, 'permission');
        $this->assertSame([$limit, ['type' => 'mailingList', 'recordId' => $this->lists[1]]], ApiTestCase::withoutTags($byKey[Permission::MessagesBroadcastSend->value]['limitedTo'] ?? null));
        $this->assertSame([['id' => $role->public_id, 'name' => $role->name]], ApiTestCase::withoutTags($byKey[Permission::MessagesBroadcastSend->value]['roles']));
        $this->assertArrayNotHasKey(Permission::MessagesBroadcastView->value, $byKey, 'A permission never limited is not given by a limited holding.');
        $this->assertSame(2, DB::table('role_grants')->where('person_id', $person->id)->whereNotNull('limit_type')->count());
        $entry = DB::table('audit_entries')->where('record_type', 'roleGrant')->where('record_public_id', $given->json('id'))->first();
        $this->assertNotNull($entry);
        $this->assertStringContainsString($this->lists[0], (string) $entry->changes);
    }

    public function test_give_role_refuses_a_limit_its_role_gives_nothing_under_a_record_not_there_and_an_undeclared_field(): void
    {
        $as = $this->signedIn($this->admin());
        $person = $this->person();
        $path = '/api/v1/people/'.$person->public_id.'/roleGrants';
        $sender = $this->sender();

        $this->callOperation('POST', $path, ['roleId' => $this->role(self::everyPermissionOf([Area::Events]))->public_id, 'limit' => ['type' => 'mailingList', 'recordId' => $this->lists[0]]], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'limitNotAllowed')->assertJsonStructure(['error' => ['fields' => ['limit.type']]]);
        $this->callOperation('POST', $path, ['roleId' => $sender->public_id, 'limit' => ['type' => 'mailingList', 'recordId' => $this->ids->next()->value]], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['limit.recordId']]]);
        $this->callOperation('POST', $path, ['roleId' => $sender->public_id, 'limit' => ['type' => 'program', 'recordId' => $this->lists[0]]], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'limitNotAllowed')->assertJsonStructure(['error' => ['fields' => ['limit.type']]]);
        $this->callOperation('POST', $path, ['roleId' => $sender->public_id, 'limit' => ['type' => 'room', 'recordId' => $this->lists[0]]], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['limit.type']]]);
        $this->callOperation('POST', $path, ['roleId' => $sender->public_id, 'limit' => ['type' => 'mailingList', 'recordId' => $this->lists[0], 'more' => 1]], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['limit.more']]]);
        $this->callOperation('POST', $path, ['roleId' => $sender->public_id, 'limit' => []], $as)->assertStatus(400);

        $this->assertSame(0, DB::table('role_grants')->where('person_id', $person->id)->count());
    }

    public function test_change_given_role_sets_changes_keeps_and_takes_away_a_limit(): void
    {
        $as = $this->signedIn($this->admin());
        $person = $this->person();
        $role = $this->sender();
        $grant = $this->grantRoleTo($person, $role);
        $path = '/api/v1/people/'.$person->public_id.'/roleGrants/'.$grant->public_id;
        $first = ['type' => 'mailingList', 'recordId' => $this->lists[0]];

        $this->callOperation('PATCH', $path, ['endsAt' => null, 'limit' => $first], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(200)->assertJsonPath('limit', $first);
        $this->assertRefused('permissionMissing', $this->getAuthorizer()->checkRecord($this->callerOf($person), Permission::MessagesBroadcastSend, new SentToLists([$this->lists[1]])));
        $this->callOperation('PATCH', $path, ['endsAt' => null], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(200)->assertJsonPath('limit', $first);
        $this->callOperation('PATCH', $path, ['endsAt' => null, 'limit' => ['type' => 'mailingList', 'recordId' => $this->ids->next()->value]], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperation('PATCH', $path, ['endsAt' => null, 'limit' => null], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(200)->assertJsonPath('limit', null);
        $this->assertTrue($this->getAuthorizer()->checkRecord($this->callerOf($person), Permission::MessagesBroadcastSend, new SentToLists([$this->lists[1]])), 'With the limit taken away the role gives it everywhere.');

        $limited = $this->grantLimited($person, $role, $this->lists[1]);
        $this->callOperation('PATCH', $path, ['endsAt' => null, 'limit' => ['type' => 'mailingList', 'recordId' => $this->lists[1]]], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(409)->assertJsonPath('error.code', 'roleAlreadyHeld');
        $this->callOperation('PATCH', '/api/v1/people/'.$person->public_id.'/roleGrants/'.$limited->public_id, ['endsAt' => null, 'limit' => null], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(409)->assertJsonPath('error.code', 'roleAlreadyHeld');
        $this->assertSame($this->lists[1], $limited->fresh()?->limit_record);
        $this->assertNull($grant->fresh()?->limit_record);
    }

    public function test_the_holders_of_a_permission_name_the_limits_of_one_who_holds_it_only_under_limits(): void
    {
        $role = $this->sender();
        $limited = $this->person();
        $this->grantLimited($limited, $role, $this->lists[0]);
        $everywhere = $this->person();
        $this->grantRoleTo($everywhere, $role);
        $this->grantLimited($everywhere, $role, $this->lists[1]);

        $holdings = $this->app->make(RoleGrantReader::class)->listHolders(Permission::MessagesBroadcastSend);
        $byPerson = [];
        foreach ($holdings as $holding) {
            $byPerson[$holding->person->id] = array_map(static fn (GrantLimit $limit): string => $limit->recordId, $holding->limitedTo);
        }

        $this->assertSame([$this->lists[0]], $byPerson[$limited->id] ?? null);
        $this->assertSame([], $byPerson[$everywhere->id] ?? null, 'A person who holds it everywhere is listed with no limit.');
    }

    public function test_a_merge_folds_two_holdings_only_under_the_same_limit(): void
    {
        $kept = $this->person();
        $merged = $this->person();
        $role = $this->sender();
        $keptLimited = $this->grantLimited($kept, $role, $this->lists[0]);
        $sameLimit = $this->grantLimited($merged, $role, $this->lists[0]);
        $otherLimit = $this->grantLimited($merged, $role, $this->lists[1]);
        $noLimit = $this->grantRoleTo($merged, $role);

        $result = $this->asSomeone(fn (): Person|Refusal => $this->app->make(PersonMerger::class)->merge($kept, $merged));

        $this->assertInstanceOf(Person::class, $result);
        $this->assertNull($this->stored(RoleGrant::class)->find($sameLimit->id), 'The holding under the same limit is folded into the kept one.');
        $this->assertSame($kept->id, $keptLimited->fresh()?->person_id);
        $this->assertSame([$kept->id, $this->lists[1]], [$otherLimit->fresh()?->person_id, $otherLimit->fresh()?->limit_record]);
        $this->assertSame([$kept->id, null], [$noLimit->fresh()?->person_id, $noLimit->fresh()?->limit_record]);
    }

    /**
     * Assert an answer is a refusal with a code.
     *
     * @param  string  $code  The code expected.
     * @param  true|Refusal  $answer  The answer.
     * @param  string  $message  What the assertion is about.
     */
    private function assertRefused(string $code, true|Refusal $answer, string $message = ''): void
    {
        $this->assertInstanceOf(Refusal::class, $answer, $message);
        $this->assertSame($code, $answer->code->value, $message);
    }

    /**
     * A role that sends broadcasts and reads them, of this test's own.
     */
    private function sender(): Role
    {
        return $this->role(self::SENDER);
    }

    /**
     * Give a person a role limited to one mailing list, given by nobody.
     *
     * @param  Person  $person  The person.
     * @param  Role  $role  The role.
     * @param  string  $listId  The list's id.
     */
    private function grantLimited(Person $person, Role $role, string $listId): RoleGrant
    {
        $grant = $this->asSomeone(fn (): RoleGrant|Refusal => $this->app->make(RoleGrantService::class)->grantRole($person, $role, null, ActedBy::system(), new GrantLimit(HoldingLimitType::MailingList, $listId)));
        $this->assertInstanceOf(RoleGrant::class, $grant);

        return $grant;
    }

    /**
     * The permission function made again, so it takes the contracts the test bound.
     */
    private function getAuthorizer(): Authorizer
    {
        $this->app->forgetInstance(Authorizer::class);
        $this->app->forgetInstance(PermissionFunction::class);

        return $this->app->make(Authorizer::class);
    }
}
