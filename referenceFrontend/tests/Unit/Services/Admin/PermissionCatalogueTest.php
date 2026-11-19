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
        $this->assertSame(['system.role.view', 'members.person.list', 'members.secondFactor.reset', 'members.signIn.own'], $keys($all));
        $this->assertCount(2, $transport->calls);
        $this->assertSame(['members.secondFactor.reset'], $keys(PermissionCatalogue::apart($all)));
        $this->assertSame(['system.role.view', 'members.person.list', 'members.secondFactor.reset', 'members.signIn.own'], $keys(PermissionCatalogue::forKeys($all)), 'No permission is for a person only.');
    }

    public function test_a_refusal_of_any_page_is_the_answer(): void
    {
        $transport = new FakeApiTransport([[403, (string) json_encode(A::refusal('permissionMissing'))]]);

        $this->assertInstanceOf(Refusal::class, (new PermissionCatalogue(new ApiClient($transport)))->all());
    }
}
