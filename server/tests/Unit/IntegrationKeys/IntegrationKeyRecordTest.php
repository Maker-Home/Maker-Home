<?php

declare(strict_types=1);

namespace Tests\Unit\IntegrationKeys;

use App\Enums\Catalogue\Permission;
use App\Enums\IntegrationKeys\IntegrationKeyKind;
use App\Models\IntegrationKeys\IntegrationKey;
use PHPUnit\Framework\TestCase;

/**
 * What a key's record says it was given, and so what it is for (docs/design.md API-17, API-22): a stored
 * permission the catalogue no longer holds is left out, so the key holds less and never more and never
 * fails, and the kind is worked out from what is left.
 */
final class IntegrationKeyRecordTest extends TestCase
{
    public function test_a_stored_permission_the_catalogue_no_longer_holds_is_left_out(): void
    {
        $key = new IntegrationKey(['permissions' => ['system.renamedLongAgo', 'system.job.view']]);

        $this->assertSame([Permission::SystemJobView], $key->givenPermissions());
        $this->assertSame(IntegrationKeyKind::General, $key->kind());
    }

    public function test_the_kind_follows_from_the_permissions(): void
    {
        $this->assertSame(IntegrationKeyKind::Frontend, (new IntegrationKey(['permissions' => ['system.callerAddress.state']]))->kind());
        $this->assertSame(IntegrationKeyKind::General, (new IntegrationKey(['permissions' => ['system.job.view']]))->kind());
    }

    public function test_permissions_that_fit_no_kind_are_never_a_kind(): void
    {
        $this->expectException(\LogicException::class);

        (new IntegrationKey(['permissions' => ['system.callerAddress.state', 'system.job.view']]))->kind();
    }
}
