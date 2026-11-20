<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\People\ChangePersonRequest;
use App\Http\Requests\Roles\ChangeGivenRoleRequest;
use App\Http\Requests\Roles\ChangeRoleRequest;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\HoldingUses;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\HoldingRef;
use App\Support\Permissions\RoleDefinition;
use App\Support\PublicId;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Api\GuardedWrites;
use Tests\Support\IntegrationKeys\KeyActsTestCase;

/**
 * The writes of roles take their record's tag (docs/design.md API-26, PRM-4, PRM-8), the clock stopped: a role's
 * change and its retirement take the role's, and a change of a role given to a person, which has no read of its
 * own, takes the person's. Each is refused without it and from a tag another's change moved past, with nothing
 * written and no audit entry, and taken from the current one; a change of a role answers it with its new tag. A
 * weak tag and `*` are refused as malformed, and a personal token and an integration key are held to it as a
 * person is. Only a system admin writes a role, and a system admin reads every one, so no caller writes a role
 * they may not read. When a given role was last used is stamped as it is used, and leaves the person's tag.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class RoleTagsTest extends KeyActsTestCase
{
    use GuardedWrites;

    /** @var ?array<string, string> The headers of the other system admin, who changes a record meanwhile. */
    private ?array $other = null;

    /** @var array<string, string> The path of each given role, by the read of its person. */
    private array $given = [];

    /**
     * @return list<class-string>
     */
    #[\Override]
    protected function formRequests(): array
    {
        return [ChangeRoleRequest::class, ChangeGivenRoleRequest::class, ChangePersonRequest::class];
    }

    public function test_each_write_of_roles_is_refused_without_the_tag_and_from_a_stale_one_and_taken_from_the_current_one(): void
    {
        [, $as] = $this->signedIn([Permission::SystemGlobalAdmin]);

        $this->assertRefusedWithoutTag($this->writes(), $as);
        $this->assertStaleRefusedAndCurrentTaken($this->writes(), $as);
    }

    public function test_a_weak_tag_and_any_tag_are_refused_as_malformed(): void
    {
        [, $as] = $this->signedIn([Permission::SystemGlobalAdmin]);

        $this->assertWeakAndAnyRefused($this->writes()['changeRole'], $as);
    }

    public function test_a_personal_token_and_an_integration_key_are_held_to_the_tag_as_a_person_is(): void
    {
        [, $token] = $this->withPersonalToken([Permission::SystemGlobalAdmin]);
        $key = $this->key([Permission::SystemGlobalAdmin]);

        $this->assertGuardedFor($this->writes()['changeRole'], $token, 'A personal token');
        $this->assertGuardedFor($this->writes()['changeRole'], ['MH-Integration-Key' => $key->text->text()], 'An integration key');
    }

    public function test_a_given_role_used_leaves_its_persons_tag(): void
    {
        [, $as] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $read = ($this->writes()['changeGivenRole']['record'])();
        $before = $this->callOperation('GET', $read, headers: $as)->assertStatus(200)->json('etag');
        $grant = (int) DB::table('role_grants')->where('public_id', basename($this->given[$read]))->value('id');
        $person = PublicId::fromText(basename($read));
        $this->assertInstanceOf(PublicId::class, $person);

        $this->app->make(HoldingUses::class)->stamp($person, [HoldingRef::roleGrant($grant)]);
        $this->assertNotNull($this->callOperation('GET', $read, headers: $as)->json('roles.0.lastUsedAt'), 'The use is shown.');

        $this->assertSame($before, $this->callOperation('GET', $read, headers: $as)->assertStatus(200)->json('etag'));
    }

    /**
     * Each guarded write of roles, on a record of its own.
     *
     * @return array<string, array{record: \Closure(): string, write: \Closure(string, array<string, string>): TestResponse<Response>, meanwhile: \Closure(string): void, stored: \Closure(string): mixed, answersOther?: bool}>
     */
    private function writes(): array
    {
        $other = $this->other ??= $this->signedIn([Permission::SystemGlobalAdmin])[1];
        $role = fn (): string => '/api/v1/roles/'.$this->role()->public_id;
        $renameRole = function (string $read) use ($other): void {
            $this->callOperation('PATCH', $read, ['name' => 'Renamed '.bin2hex(random_bytes(3))], $this->withTagOf($read, $other))->assertStatus(200);
        };
        $storedRole = static fn (string $read): array => (array) DB::table('roles')->where('public_id', basename($read))->first();

        return [
            'changeRole' => ['record' => $role, 'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('PATCH', $read, ['name' => 'Changed '.bin2hex(random_bytes(3))], $headers), 'meanwhile' => $renameRole, 'stored' => $storedRole],
            'retireRole' => ['record' => $role, 'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('DELETE', $read, headers: $headers), 'meanwhile' => $renameRole, 'stored' => $storedRole],
            'changeGivenRole' => [
                'record' => function (): string {
                    $person = $this->people->person();
                    $grant = $this->app->make(RoleGrantService::class)->give($person, $this->role(), null, ActedBy::system());
                    $this->assertInstanceOf(RoleGrant::class, $grant);
                    $read = '/api/v1/people/'.$person->public_id;
                    $this->given[$read] = $read.'/givenRoles/'.$grant->public_id;

                    return $read;
                },
                'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('PATCH', $this->given[$read], ['endsAt' => now()->addDays(3)->toIso8601String()], $headers),
                'meanwhile' => function (string $read) use ($other): void {
                    $this->callOperation('PATCH', $read, ['displayName' => 'Renamed '.bin2hex(random_bytes(3))], $this->withTagOf($read, $other))->assertStatus(200);
                },
                'stored' => fn (string $read): array => (array) DB::table('role_grants')->where('public_id', basename($this->given[$read]))->first(),
                'answersOther' => true,
            ],
        ];
    }

    /**
     * A role of the test's own that gives nothing.
     */
    private function role(): Role
    {
        $levels = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = Level::None;
        }

        return $this->app->make(RoleService::class)->create(new RoleDefinition('Role '.bin2hex(random_bytes(6)), new AreaLevels($levels), []));
    }
}
