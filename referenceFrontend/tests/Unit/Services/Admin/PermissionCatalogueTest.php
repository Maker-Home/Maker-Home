<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Admin;

use App\ApiClient\ApiClient;
use App\ApiClient\Permission;
use App\ApiClient\Refusal;
use App\Services\Admin\PermissionCatalogue;
use App\Support\Admin\Permissions\PermissionGrid;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\FakeApiTransport;

/**
 * The catalogue of permissions is read whole, page after page, its grid holds every permission a role can be given and
 * nothing built in, and a refusal of any page is the answer.
 */
final class PermissionCatalogueTest extends TestCase
{
    public function test_the_whole_catalogue_is_read_page_after_page(): void
    {
        $catalogue = A::catalogue();
        $transport = new FakeApiTransport([
            [200, (string) json_encode(A::list(array_slice($catalogue, 0, 200), 'next'))],
            [200, (string) json_encode(A::list(array_slice($catalogue, 200)))],
        ]);

        $all = $this->catalogue($transport)->all();

        $this->assertIsArray($all);
        $this->assertSame(array_column($catalogue, 'key'), array_map(static fn (Permission $permission): string => $permission->key, $all));
        $this->assertCount(2, $transport->calls);
    }

    public function test_the_grid_holds_every_permission_a_role_can_be_given_and_nothing_built_in(): void
    {
        $catalogue = A::catalogue();
        $transport = new FakeApiTransport([[200, (string) json_encode(A::list($catalogue))]]);

        $grid = $this->catalogue($transport)->grid();

        $this->assertInstanceOf(PermissionGrid::class, $grid);
        $givable = array_column(array_filter($catalogue, static fn (array $permission): bool => ($permission['builtIn'] ?? false) !== true), 'key');
        $this->assertEqualsCanonicalizing($givable, $grid->keys());
        $this->assertSame('system.globalAdmin', $grid->keys()[0], 'All permissions stands first.');
    }

    public function test_what_a_makers_roles_give_is_what_a_role_gives_for_every_record_read_page_after_page(): void
    {
        $limited = [...A::personPermission('members.personList.view'), 'limitedTo' => [['type' => 'area', 'recordId' => A::id('woodshop')]]];
        $byStanding = [...A::personPermission('members.websiteDirectory.view'), 'roles' => [], 'grantedInGoodStanding' => true];
        $transport = new FakeApiTransport([
            [200, (string) json_encode(A::list([A::personPermission('system.role.view'), $limited], 'next'))],
            [200, (string) json_encode(A::list([$byStanding, A::personPermission('members.secondFactor.reset')]))],
        ]);

        $given = $this->catalogue($transport)->listGrantedByRoles(A::id('maker'));

        $this->assertSame(['system.role.view', 'members.secondFactor.reset'], $given);
        $this->assertCount(2, $transport->calls);
    }

    public function test_a_refusal_of_any_page_is_the_answer(): void
    {
        $transport = new FakeApiTransport([[403, (string) json_encode(A::refusal('permissionMissing'))]]);

        $this->assertInstanceOf(Refusal::class, $this->catalogue($transport)->all());
    }

    /**
     * The catalogue over a fake transport.
     *
     * @param  FakeApiTransport  $transport  The answers.
     */
    private function catalogue(FakeApiTransport $transport): PermissionCatalogue
    {
        return new PermissionCatalogue(new ApiClient($transport), new NullLogger);
    }
}
