<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Admin;

use App\ApiClient\ApiClient;
use App\ApiClient\Permission;
use App\ApiClient\Refusal;
use App\Services\Admin\PermissionCatalogue;
use PHPUnit\Framework\TestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\FakeApiTransport;

final class PermissionCatalogueTest extends TestCase
{
    public function test_the_whole_catalogue_is_read_page_after_page(): void
    {
        [$first, $second, $apart, $signIn] = A::catalogue();
        $transport = new FakeApiTransport([
            [200, (string) json_encode(A::list([$first, $second], 'next'))],
            [200, (string) json_encode(A::list([$apart, $signIn]))],
        ]);

        $all = (new PermissionCatalogue(new ApiClient($transport)))->all();

        $this->assertIsArray($all);
        $keys = static fn (array $permissions): array => array_map(static fn (Permission $permission): string => $permission->key, $permissions);
        $this->assertSame(['system.role.view', 'members.person.identify', 'members.personList.view', 'members.secondFactor.reset', 'members.signIn.own'], $keys($all));
        $this->assertCount(2, $transport->calls);
        $this->assertSame(['members.secondFactor.reset'], $keys(PermissionCatalogue::apart($all)));
        $this->assertSame(['system.role.view', 'members.person.identify', 'members.personList.view', 'members.secondFactor.reset', 'members.signIn.own'], $keys(PermissionCatalogue::forKeys($all)), 'No permission is for a person only.');
    }

    public function test_a_key_is_offered_no_permission_that_no_role_gives(): void
    {
        $transport = new FakeApiTransport([[200, (string) json_encode(A::list([...A::catalogue(), A::permission('members.websiteDirectory.view', 'members', 'none', 'Search the website directory.')]))]]);

        $all = (new PermissionCatalogue(new ApiClient($transport)))->all();

        $this->assertIsArray($all);
        $this->assertNotContains('members.websiteDirectory.view', array_map(static fn (Permission $permission): string => $permission->key, PermissionCatalogue::forKeys($all)));
    }

    public function test_what_a_makers_roles_give_is_what_a_role_gives_for_every_record_read_page_after_page(): void
    {
        $limited = [...A::personPermission('members.person.list'), 'limitedTo' => [['type' => 'area', 'recordId' => A::id('woodshop')]]];
        $byStanding = [...A::personPermission('members.websiteDirectory.view'), 'roles' => [], 'heldInGoodStanding' => true];
        $transport = new FakeApiTransport([
            [200, (string) json_encode(A::list([A::personPermission('system.role.view', 'system.role.mine.view'), $limited], 'next'))],
            [200, (string) json_encode(A::list([$byStanding, A::personPermission('members.secondFactor.reset')]))],
        ]);

        $given = (new PermissionCatalogue(new ApiClient($transport)))->givenByRoles(A::id('maker'));

        $this->assertSame(['system.role.view', 'members.secondFactor.reset'], $given);
        $this->assertCount(2, $transport->calls);
    }

    public function test_a_refusal_of_any_page_is_the_answer(): void
    {
        $transport = new FakeApiTransport([[403, (string) json_encode(A::refusal('permissionMissing'))]]);

        $this->assertInstanceOf(Refusal::class, (new PermissionCatalogue(new ApiClient($transport)))->all());
    }
}
