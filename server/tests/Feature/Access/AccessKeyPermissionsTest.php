<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use Tests\Feature\IntegrationKeys\IntegrationKeysTestCase;

/**
 * What a key may be given of the area access (docs/design.md PRM-12, PRM-14, ACC-8, ACC-4): an admin who
 * holds the area at manage gives a key the check, with no end and no export permission, since it reads no
 * personal data, and is refused making printed codes, which is for a person only, however much the admin
 * holds. Listing codes reads personal data, so a key given it needs an end and a maker who may export.
 */
final class AccessKeyPermissionsTest extends IntegrationKeysTestCase
{
    public function test_a_key_may_be_given_the_check_with_no_end(): void
    {
        $admin = $this->admin([Area::System->value => Level::Manage, Area::Access->value => Level::Manage]);

        $made = $this->makeKey($admin['headers'], [Permission::AccessCheckStart->value]);

        $this->callOperation('GET', '/api/v1/integrationKeys/'.$made['id'], null, $admin['headers'])
            ->assertOk()->assertJsonPath('permissions', [Permission::AccessCheckStart->value]);
    }

    public function test_a_key_is_refused_making_printed_codes_whoever_makes_it(): void
    {
        $admin = $this->admin([Area::System->value => Level::Manage, Area::Access->value => Level::Manage], [Permission::ReportsPersonalDataExport]);

        $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Too much', 'permissions' => [Permission::AccessCheckStart->value, Permission::AccessPrintedCodeManage->value]], $admin['headers'])
            ->assertStatus(422)->assertJsonPath('error.code', 'personOnlyPermission')->assertJsonStructure(['error' => ['fields' => ['permissions']]]);
    }

    public function test_a_key_that_lists_codes_needs_the_export_permission_and_an_end(): void
    {
        $plain = $this->admin([Area::System->value => Level::Manage, Area::Access->value => Level::Manage]);
        $exporter = $this->admin([Area::System->value => Level::Manage, Area::Access->value => Level::Manage], [Permission::ReportsPersonalDataExport]);
        $listing = ['name' => 'Lists codes', 'permissions' => [Permission::AccessPrintedCodeView->value]];

        $this->callOperation('POST', '/api/v1/integrationKeys', $listing, $plain['headers'])
            ->assertStatus(422)->assertJsonPath('error.code', 'exportPermissionNeeded');
        $this->callOperation('POST', '/api/v1/integrationKeys', $listing, $exporter['headers'])
            ->assertStatus(422)->assertJsonPath('error.code', 'endDateNeeded');
    }
}
