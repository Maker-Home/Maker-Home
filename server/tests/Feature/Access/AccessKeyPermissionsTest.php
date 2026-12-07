<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use Tests\Feature\IntegrationKeys\IntegrationKeysTestCase;

/**
 * What a key may be given of the area access (docs/design.md PRM-12, PRM-14, ACC-8, ACC-13): an admin who
 * holds every permission of the area gives a key the check, with no end.
 */
final class AccessKeyPermissionsTest extends IntegrationKeysTestCase
{
    public function test_a_key_may_be_given_the_check_with_no_end(): void
    {
        $admin = $this->admin(self::everyPermissionOf([Area::System, Area::Access]));

        $made = $this->makeKey($admin['headers'], [Permission::AccessAccessCheck->value, Permission::AccessToolSessionEnd->value]);

        $this->callOperation('GET', '/api/v1/integrationKeys/'.$made['id'], null, $admin['headers'])
            ->assertOk()->assertJsonPath('permissions', [Permission::AccessAccessCheck->value, Permission::AccessToolSessionEnd->value]);
    }
}
