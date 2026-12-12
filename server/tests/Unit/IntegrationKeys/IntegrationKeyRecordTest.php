<?php

declare(strict_types=1);

namespace Tests\Unit\IntegrationKeys;

use App\Enums\Catalogue\Permission;
use App\Enums\IntegrationKeys\IntegrationKeyType;
use App\Models\IntegrationKeys\IntegrationKey;
use PHPUnit\Framework\TestCase;

/**
 * What a key's record says it was given, and so what it is for (docs/design.md API-17, API-22): a stored
 * permission the catalogue no longer holds is left out, so the key holds less and never more and never
 * fails, and the type is worked out from what is left.
 */
final class IntegrationKeyRecordTest extends TestCase
{
    public function test_a_stored_permission_the_catalogue_no_longer_holds_is_left_out(): void
    {
        $key = new IntegrationKey(['permissions' => ['system.renamedLongAgo', 'system.job.view', 'system.scheduledJob.view']]);

        $this->assertSame([Permission::SystemJobView, Permission::SystemScheduledJobView], $key->listGrantedPermissions());
        $this->assertSame(IntegrationKeyType::General, $key->type());
    }

    public function test_the_type_follows_from_the_permissions(): void
    {
        $this->assertSame(IntegrationKeyType::Frontend, (new IntegrationKey(['permissions' => ['system.callerAddress.state']]))->type());
        $this->assertSame(IntegrationKeyType::General, (new IntegrationKey(['permissions' => ['system.job.view', 'system.scheduledJob.view']]))->type());
    }

    public function test_permissions_that_fit_no_type_are_never_a_type(): void
    {
        $this->expectException(\LogicException::class);

        (new IntegrationKey(['permissions' => ['system.callerAddress.state', 'system.job.view', 'system.scheduledJob.view']]))->type();
    }
}
