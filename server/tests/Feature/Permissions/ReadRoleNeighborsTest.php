<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\RoleDefinition;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\SignIn\SignInTestCase;
use Tests\Support\Roles\GrantsPermissions;

/**
 * readRoleNeighbors (docs/design.md ADM-1, PRM-3): a role's place in the list of roles, the oldest first, as
 * listing the roles gives it. The roles on either side are those beside it on the list's own pages, with its
 * place and the list's total, each named by its name; every caller the list answers steps through it, a
 * personal token and an integration key as a person holding the permission does; every caller the list
 * refuses is refused here in the same words and counted the same; and the call is refused for a deleted role
 * and an id that names no role, as reading the role is, and for a field, since the list takes no filter.
 */
final class ReadRoleNeighborsTest extends SignInTestCase
{
    use GrantsPermissions;

    public function test_the_roles_on_either_side_are_those_beside_it_on_the_lists_own_pages(): void
    {
        $viewer = $this->signedIn($this->holding([Permission::SystemRoleView]));
        $made = [$this->role(), $this->role(), $this->role()];

        $walked = $this->assertStepsAsListed($viewer, $this->idsOf($made), 'a viewer');

        $this->assertSame($this->idsOf($made), array_slice($walked, -3), 'The oldest first, so the roles made last end the list.');
        $middle = $this->neighborsOf($made[1]->public_id, $viewer)->assertStatus(200);
        $this->assertSame([$made[0]->name, $made[2]->name], [$middle->json('previous.name'), $middle->json('next.name')], 'A neighbor is named by its name, as the list gives it.');
        $this->assertSame(['etag', 'previous', 'next', 'place', 'totalSize', 'totalSizeIsMore', 'inList'], array_keys((array) $middle->json()));
        $this->assertSame(['id', 'etag', 'name'], array_keys((array) $middle->json('previous')), 'A neighbor carries its id, its tag and its name, and nothing else.');
        $this->assertNull($this->neighborsOf($made[2]->public_id, $viewer)->json('next'), 'The last role has none after it.');
    }

    public function test_every_type_of_caller_the_list_answers_steps_through_it_and_every_caller_it_refuses_is_refused_in_the_same_words_and_counted_the_same(): void
    {
        $person = $this->holding([Permission::SystemRoleView]);
        $answered = [
            'a role that gives the permission' => $this->signedIn($person),
            'a personal token of that person' => $this->callers->withPersonalToken($person)['headers'],
            'an integration key given the permission' => $this->keyOf($person, [Permission::SystemRoleView]),
        ];
        $refused = [
            'no credential' => [[], 401],
            'a person without the permission' => [$this->signedIn($this->holding([Permission::SystemClientView])), 403],
            'a personal token whose person lacks it' => [$this->callers->withPersonalToken()['headers'], 403],
            'an integration key without it' => [$this->keyOf($person, []), 403],
            'a personal token narrowed to reading members, of a person who holds the permission' => [$this->callers->withPersonalToken($person, [TokenScope::MembersRead, TokenScope::RolePowers])['headers'], 403],
        ];
        $made = [$this->role(), $this->role()];
        foreach ($answered as $who => $headers) {
            $this->assertStepsAsListed($headers, $this->idsOf($made), $who);
        }

        foreach ($refused as $who => [$headers, $status]) {
            $before = $this->refusalsCounted();
            $listed = $this->callOperation('GET', '/api/v1/roles', headers: $headers)->assertStatus($status);
            $countedByList = $this->refusalsCounted() - $before;
            $placed = $this->neighborsOf($made[0]->public_id, $headers)->assertStatus($status);

            $this->assertSame($listed->json('error'), $placed->json('error'), "{$who}: refused as the list refuses them.");
            $this->assertSame(['error'], array_keys((array) $placed->json()), "{$who}: nothing of the list is answered.");
            $this->assertSame($countedByList, $this->refusalsCounted() - $before - $countedByList, "{$who}: counted as the list counts it.");
        }
        $this->neighborsOf($made[0]->public_id, [])->assertJsonPath('error.code', 'noCredential');
        $this->neighborsOf($made[0]->public_id, $refused['a person without the permission'][0])->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'system.role.view');
    }

    public function test_a_deleted_role_and_an_unknown_id_are_refused_as_reading_the_role_is_and_the_read_takes_no_field(): void
    {
        $viewer = $this->signedIn($this->holding([Permission::SystemRoleView]));
        $role = $this->role();
        $deleted = $this->role();
        $this->app->make(RoleService::class)->retire($deleted, ActedBy::system());
        $path = '/api/v1/roles/'.$role->public_id.'/neighbors';

        foreach ([$deleted->public_id, 'Unknown'.bin2hex(random_bytes(12))] as $id) {
            $read = $this->callOperation('GET', '/api/v1/roles/'.$id, headers: $viewer)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
            $placed = $this->neighborsOf($id, $viewer)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
            $this->assertSame($read->json('error'), $placed->json('error'), 'Refused as reading the role is.');
        }
        foreach (['cursor' => 'abc', 'limit' => '2', 'returnTotalSize' => 'true'] as $field => $value) {
            $this->callOperation('GET', "{$path}?{$field}={$value}", headers: $viewer)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => [$field]]]);
        }
    }

    /**
     * Walk the whole list, a hundred to a page, and hold each of the roles given to its place: the rows on
     * either side, its place, the list's total, and an answer that is not stored.
     *
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  list<string>  $roles  The roles' ids, the oldest first.
     * @param  string  $case  The case, for a failure.
     * @return list<string> The ids the walk passed, in order.
     */
    private function assertStepsAsListed(array $headers, array $roles, string $case): array
    {
        $walked = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/roles?limit=100'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $headers)->assertStatus(200);
            foreach ((array) $page->json('items') as $item) {
                $walked[] = (string) ((array) $item)['id'];
            }
            $next = $page->json('nextCursor');
            $cursor = is_string($next) ? $next : null;
        } while ($cursor !== null);
        $total = (int) $this->callOperation('GET', '/api/v1/roles?limit=1&returnTotalSize=true', headers: $headers)->assertStatus(200)->json('totalSize');
        foreach ($roles as $role) {
            $place = array_search($role, $walked, true);
            $this->assertIsInt($place, "{$case}: {$role} is listed.");
            $placed = $this->neighborsOf($role, $headers)->assertStatus(200);
            $this->assertSame($walked[$place - 1] ?? null, $placed->json('previous.id'), "{$case}: before {$role}.");
            $this->assertSame($walked[$place + 1] ?? null, $placed->json('next.id'), "{$case}: after {$role}.");
            $this->assertSame([$place + 1, $total, true, false], [$placed->json('place'), $placed->json('totalSize'), $placed->json('inList'), $placed->json('totalSizeIsMore')], "{$case}: the place of {$role}.");
            $this->assertStringContainsString('no-store', (string) $placed->headers->get('Cache-Control'));
        }

        return $walked;
    }

    /**
     * The headers of a person signed in through a new client.
     *
     * @param  Person  $person  The person.
     * @return array<string, string>
     */
    private function signedIn(Person $person): array
    {
        return $this->callers->signedIn($person)['headers'];
    }

    /**
     * A role of this test's own, holding no permission.
     */
    private function role(): Role
    {
        return $this->app->make(RoleService::class)->create(new RoleDefinition('Role '.bin2hex(random_bytes(8)), []));
    }

    /**
     * A person holding a role of exactly these permissions.
     *
     * @param  list<Permission>  $permissions  What the role gives.
     */
    private function holding(array $permissions): Person
    {
        $person = $this->people->withSignIn();
        $this->grantPermissions($person, $permissions);

        return $person;
    }

    /**
     * A key a person made, given some of their permissions.
     *
     * @param  Person  $maker  Who made it.
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string> The header that presents it.
     */
    private function keyOf(Person $maker, array $permissions): array
    {
        $made = $this->app->make(IntegrationKeyService::class)->make('Key '.bin2hex(random_bytes(6)), $permissions, CarbonImmutable::now()->addDays(30), null, $maker->publicId());

        return ['MH-Integration-Key' => $made->text->text()];
    }

    /**
     * The public ids of roles.
     *
     * @param  list<Role>  $roles  The roles.
     * @return list<string>
     */
    private function idsOf(array $roles): array
    {
        return array_map(static fn (Role $role): string => $role->public_id, $roles);
    }

    /**
     * A role's place.
     *
     * @param  string  $roleId  The role's id.
     * @param  array<string, string>  $headers  The caller's headers.
     * @return TestResponse<Response>
     */
    private function neighborsOf(string $roleId, array $headers): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/roles/'.$roleId.'/neighbors', headers: $headers);
    }

    /**
     * Every refusal for a missing permission counted so far (SEC-28).
     */
    private function refusalsCounted(): int
    {
        return (int) DB::table('security_events')->where('type', 'permissionRefused')->sum('count');
    }
}
