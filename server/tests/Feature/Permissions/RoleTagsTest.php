<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\People\ChangePersonRequest;
use App\Http\Requests\Roles\ChangeRoleGrantRequest;
use App\Http\Requests\Roles\ChangeRoleRequest;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\GrantUses;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\GrantRef;
use App\Support\Permissions\RoleDefinition;
use App\Support\PublicId;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Api\GuardedWrites;
use Tests\Support\IntegrationKeys\KeyActsTestCase;

/**
 * The writes of roles take their record's tag, a role's change and retirement the role's and a change of a role given
 * to a person the role grant's, as its row of the list gives it, and a holding's stamp of use leaves the person's tag
 * (API-26, PRM-4, PRM-8).
 *
 * Out of the default run: `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class RoleTagsTest extends KeyActsTestCase
{
    use GuardedWrites;

    /** @var ?array<string, string> The headers of the other system admin, who changes a record meanwhile. */
    private ?array $other = null;

    /** @var array<string, string> The read of the person each given role is given to, by the role grant's path. */
    private array $given = [];

    /**
     * @return list<class-string>
     */
    #[\Override]
    protected function formRequests(): array
    {
        return [ChangeRoleRequest::class, ChangeRoleGrantRequest::class, ChangePersonRequest::class];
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
        $given = ($this->writes()['changeRoleGrant']['record'])();
        $read = $this->given[$given];
        $before = $this->callOperation('GET', $read, headers: $as)->assertStatus(200)->json('etag');
        $grant = (int) DB::table('role_grants')->where('public_id', basename($given))->value('id');
        $person = PublicId::fromText(basename($read));
        $this->assertInstanceOf(PublicId::class, $person);

        $this->app->make(GrantUses::class)->stamp($person, [GrantRef::roleGrant($grant)]);
        $this->assertNotNull($this->callOperation('GET', $read, headers: $as)->json('roles.0.lastUsedAt'), 'The use is shown.');

        $this->assertSame($before, $this->callOperation('GET', $read, headers: $as)->assertStatus(200)->json('etag'));
    }

    /**
     * Each guarded write of roles, on a record of its own.
     *
     * @return array<string, array{record: \Closure(): string, write: \Closure(string, array<string, string>): TestResponse<Response>, meanwhile: \Closure(string): void, stored: \Closure(string): mixed, row?: string}>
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
            'changeRoleGrant' => [
                'record' => function (): string {
                    $person = $this->people->person();
                    $grant = $this->app->make(RoleGrantService::class)->grantRole($person, $this->role(), null, ActedBy::system());
                    $this->assertInstanceOf(RoleGrant::class, $grant);
                    $read = '/api/v1/people/'.$person->public_id.'/roleGrants/'.$grant->public_id;
                    $this->given[$read] = '/api/v1/people/'.$person->public_id;

                    return $read;
                },
                'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('PATCH', $read, ['endsAt' => now()->addDays(3)->toIso8601String()], $headers),
                'meanwhile' => function (string $read) use ($other): void {
                    $this->callOperation('PATCH', $read, ['endsAt' => now()->addDays(9)->toIso8601String()], $this->withRowTagOfEveryPage('/api/v1/roleGrants', basename($read), $other))->assertStatus(200);
                },
                'stored' => fn (string $read): array => (array) DB::table('role_grants')->where('public_id', basename($read))->first(),
                'row' => '/api/v1/roleGrants',
            ],
        ];
    }

    /**
     * A role of the test's own that gives nothing.
     */
    private function role(): Role
    {
        return $this->app->make(RoleService::class)->create(new RoleDefinition('Role '.bin2hex(random_bytes(6)), []));
    }
}
