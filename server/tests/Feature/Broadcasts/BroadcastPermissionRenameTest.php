<?php

declare(strict_types=1);

namespace Tests\Feature\Broadcasts;

use App\Contracts\Permissions\HoldingsCache;
use App\Enums\Catalogue\Permission;
use App\Services\Audit\MigrationWindow;
use Illuminate\Support\Facades\DB;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * A permission of the broadcasts part held by its old name is held by the new one once the rename's
 * statements have run (docs/design.md MSG-4, OPS-11), so whoever held it before holds it after: a role
 * that carries it apart carries the new name, and an integration key given it by name still reads the
 * broadcasts. The database is put back as the code before the rename kept them, inside a transaction the
 * test rolls back.
 */
final class BroadcastPermissionRenameTest extends BroadcastsTestCase
{
    /** The rename's migration, found by the end of its file name. */
    private const string MIGRATION = 'database/migrations/*_rename_blasts_to_broadcasts.php';

    public function test_a_role_and_a_key_that_hold_the_old_name_hold_the_new_one_after_the_rename(): void
    {
        [$person] = $this->signedIn([Permission::AccessBadgeEnrollmentDelete]);
        $roleIds = DB::table('role_grants')->where('person_id', $person->id)->pluck('role_id')->all();
        $key = KeysAlone::make($this->app, $this->people, [Permission::MessagesBroadcastView]);
        $files = glob(base_path(self::MIGRATION));
        $this->assertIsArray($files);
        $this->assertCount(1, $files);

        DB::beginTransaction();
        try {
            $migration = require $files[0];
            $this->app->make(MigrationWindow::class)->during(function () use ($migration, $roleIds, $key): void {
                DB::table('role_permissions_apart')->whereIn('role_id', $roleIds)->where('permission', Permission::AccessBadgeEnrollmentDelete, Permission::AccessBadgeEnrollmentMineDelete->value)->update(['permission' => 'messages.blast.view']);
                DB::update('UPDATE integration_keys SET permissions = replace(permissions::text, ?, ?)::jsonb WHERE id = ?', ['"'.Permission::MessagesBroadcastView->value.'"', '"messages.blast.view"', $key->key->id]);
                $migration->up();
            });
            $this->app->make(HoldingsCache::class)->forget();

            $this->assertSame([Permission::MessagesBroadcastView->value], DB::table('role_permissions_apart')->whereIn('role_id', $roleIds)->pluck('permission')->all());
            $this->callOperation('GET', '/api/v1/broadcasts', headers: KeysAlone::headers($key))->assertStatus(200);
        } finally {
            DB::rollBack();
        }
    }
}
