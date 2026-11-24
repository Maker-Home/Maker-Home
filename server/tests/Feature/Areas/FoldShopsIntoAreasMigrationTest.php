<?php

declare(strict_types=1);

namespace Tests\Feature\Areas;

use App\Enums\Catalogue\Area as CatalogueArea;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Level;
use App\Models\Areas\Area;
use App\Models\Hardware\Hardware;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Models\Tools\Tool;
use App\Services\Audit\AuditedConnection;
use App\Services\Audit\MigrationWindow;
use App\Services\Permissions\RoleService;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\HoldingLimit;
use App\Support\Permissions\RoleDefinition;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Psr\Log\LoggerInterface;
use Tests\Support\MemoryLogger;

/**
 * The migration that folds shops into areas (docs/design.md D284, D285): the tables are put back as they
 * were, inside a transaction that is rolled back, filled as a development site would be, and the
 * migration is run on them. Each shop becomes an area at the top with its public id, its name and its
 * retirement; each area that named a shop goes inside it, and one that named none stays at the top; a tool
 * keeps its area, a tool with a shop and no area goes into its shop's area, and a tool with neither stays
 * in none; a tool whose area is outside the shop it named keeps its area and is logged with that shop; the
 * shop hardware was added for becomes the area; a holding limited to a shop is limited to the area of the
 * same id, so its holder reaches what they reached; a key's and a role's shop permissions become the
 * area's; the kept answers of the operations whose shape changed are forgotten. Each write goes through
 * the audit path, as the migration's doing.
 */
final class FoldShopsIntoAreasMigrationTest extends AreasTestCase
{
    public function test_every_shop_area_tool_hardware_holding_and_permission_comes_across_as_the_design_says(): void
    {
        $admin = $this->manager();
        $key = $this->makeKey($this->admin([CatalogueArea::System->value => Level::Manage, CatalogueArea::Access->value => Level::View])['headers'], ['access.tool.view', 'access.area.view']);
        $levels = [];
        foreach (CatalogueArea::cases() as $area) {
            $levels[$area->value] = $area === CatalogueArea::Access ? Level::Manage : Level::None;
        }
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Folded '.$this->ids->next()->value, new AreaLevels($levels), []));
        $this->assertInstanceOf(Role::class, $role);
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $window = $this->app->make(MigrationWindow::class);
        $now = CarbonImmutable::now();
        $made = [];
        $marker = 'fold-'.$this->ids->next()->value;

        DB::beginTransaction();
        try {
            $window->during(function () use ($now, $admin, $key, $role, $marker, &$made): void {
                $this->putBackTheShops();
                // A tool keeps how its sessions run, which no shop had; the migration under test reads neither.
                $sessions = ['session_mode' => 'onAndOff', 'session_seconds' => 14400];
                $row = fn (string $table, array $values): int => (int) DB::table($table)->insertGetId(['public_id' => $this->ids->next()->value, ...$values, 'created_at' => $now, 'updated_at' => $now]);
                $made['shop'] = $row('shops', ['name' => 'Wood shop', 'retired_at' => null]);
                $made['retiredShop'] = $row('shops', ['name' => 'Old shop', 'retired_at' => $now->subDay()]);
                $made['room'] = $row('areas', ['name' => 'Wood room', 'shop_id' => $made['shop'], 'outside_door' => false]);
                $made['door'] = $row('areas', ['name' => 'Front door', 'shop_id' => null, 'outside_door' => true]);
                $made['kept'] = $row('tools', [...$sessions, 'name' => 'Table saw', 'shop_id' => $made['shop'], 'area_id' => $made['room']]);
                $made['loose'] = $row('tools', [...$sessions, 'name' => 'Bandsaw', 'shop_id' => $made['shop'], 'area_id' => null]);
                $made['lone'] = $row('tools', [...$sessions, 'name' => 'Drill', 'shop_id' => null, 'area_id' => null]);
                $made['astray'] = $row('tools', [...$sessions, 'name' => 'Planer', 'shop_id' => $made['retiredShop'], 'area_id' => $made['room']]);
                $made['atDoor'] = $row('tools', [...$sessions, 'name' => 'Jointer', 'shop_id' => $made['shop'], 'area_id' => $made['door']]);
                $made['spare'] = $row('hardware', ['name' => 'Spare reader', 'type' => 'reader', 'credential_types' => '["badge","classPass"]', 'shop_id' => $made['shop']]);
                $made['placed'] = $row('hardware', ['name' => 'Door reader', 'type' => 'reader', 'credential_types' => '["badge","classPass"]', 'shop_id' => null, 'area_id' => $made['door']]);
                $shopPublicId = (string) DB::table('shops')->where('id', $made['shop'])->value('public_id');
                $made['grant'] = $row('role_grants', ['person_id' => $admin['person']->id, 'role_id' => $role->id, 'limit_type' => 'shop', 'limit_record' => $shopPublicId]);
                DB::table('role_permissions_apart')->insert(['public_id' => $this->ids->next()->value, 'role_id' => $role->id, 'permission' => 'access.shop.manage', 'created_at' => $now, 'updated_at' => $now]);
                DB::table('integration_keys')->where('public_id', $key['id'])->update(['permissions' => json_encode(['access.tool.view', 'access.shop.view', 'access.area.view'])]);
                foreach (['createShop', 'createPerson'] as $operation) {
                    DB::table('idempotency_keys')->insert(['caller' => 'test', 'operation_id' => $operation, 'key' => $marker, 'request_fingerprint' => 'x', 'status' => 201, 'body' => '{}', 'created_at' => $now]);
                }
                $made['shopPublicId'] = $shopPublicId;
                $made['retiredPublicId'] = (string) DB::table('shops')->where('id', $made['retiredShop'])->value('public_id');
                (require database_path('migrations/2026_11_16_765101_fold_shops_into_areas_and_nest_them.php'))->up();
            });

            $shopArea = $this->stored(Area::class)->where('public_id', $made['shopPublicId'])->sole();
            $retiredArea = $this->stored(Area::class)->where('public_id', $made['retiredPublicId'])->sole();
            $this->assertSame(['Wood shop', null, null, true, null], [$shopArea->name, $shopArea->parent_id, $shopArea->ownAddress(), $shopArea->inService(), $shopArea->retired_at], 'A shop is an area at the top, with no address and in service.');
            $this->assertSame(['Old shop', true], [$retiredArea->name, $retiredArea->retired_at !== null], 'A retired shop is a retired area.');
            $this->assertSame($shopArea->id, $this->stored(Area::class)->whereKey($made['room'])->value('parent_id'), 'An area of a shop goes inside it.');
            $this->assertNull($this->stored(Area::class)->whereKey($made['door'])->value('parent_id'), 'An area of no shop stays at the top.');
            $areaOf = fn (string $tool): ?int => $this->stored(Tool::class)->whereKey($made[$tool])->sole()->area_id;
            $this->assertSame([$made['room'], $shopArea->id, null, $made['room'], $made['door']], [$areaOf('kept'), $areaOf('loose'), $areaOf('lone'), $areaOf('astray'), $areaOf('atDoor')]);
            $warned = array_values(array_filter($log->entries(), static fn (array $entry): bool => $entry['message'] === 'A tool keeps its area, outside the shop it named'));
            $this->assertEqualsCanonicalizing([$made['retiredPublicId'], $made['shopPublicId']], array_map(static fn (array $entry): mixed => $entry['context']['shopId'] ?? null, $warned), 'Each tool outside the shop it named is logged with that shop.');
            $this->assertSame([$shopArea->id, null], [$this->stored(Hardware::class)->whereKey($made['spare'])->value('added_for_area_id'), $this->stored(Hardware::class)->whereKey($made['placed'])->value('added_for_area_id')]);
            $this->assertSame($made['door'], $this->stored(Hardware::class)->whereKey($made['placed'])->value('area_id'), 'Its location is unchanged.');

            $grant = $this->stored(RoleGrant::class)->whereKey($made['grant'])->sole();
            $limit = $grant->limit();
            $this->assertInstanceOf(HoldingLimit::class, $limit);
            $this->assertTrue($limit->equals(new HoldingLimit(HoldingLimitType::Area, (string) $made['shopPublicId'])));
            $this->assertTrue($this->stored(Area::class)->whereKey($made['room'])->sole()->isUnderLimits([$limit]), 'The holder still reaches the shop\'s area.');
            $this->assertTrue($this->stored(Tool::class)->whereKey($made['loose'])->sole()->isUnderLimits([$limit]), 'And its tools.');
            $this->assertFalse($this->stored(Tool::class)->whereKey($made['atDoor'])->sole()->isUnderLimits([$limit]), 'Not the tool that stood outside it.');
            $this->assertSame(['access.area.create', 'access.area.delete', 'access.area.edit'], DB::table('role_permissions_apart')->where('role_id', $role->id)->pluck('permission')->all());
            $this->assertSame(['access.tool.view', 'access.area.view'], json_decode((string) DB::table('integration_keys')->where('public_id', $key['id'])->value('permissions'), true));
            $this->assertSame(['createPerson'], DB::table('idempotency_keys')->where('key', $marker)->pluck('operation_id')->all());
            $this->assertFalse(Schema::hasTable('shops'));

            $connection = DB::connection();
            $this->assertInstanceOf(AuditedConnection::class, $connection);
            $types = [];
            foreach ($connection->heldAuditEntries() as $entry) {
                if ($entry->actor->cause === 'migration:shopsIntoAreas') {
                    $types[$entry->recordType][$entry->action->value] = true;
                }
            }
            $this->assertArrayHasKey('created', $types['area'] ?? []);
            $this->assertArrayHasKey('updated', $types['area'] ?? []);
            $this->assertArrayHasKey('updated', $types['tool'] ?? []);
            $this->assertArrayHasKey('updated', $types['hardware'] ?? []);
            $this->assertArrayHasKey('updated', $types['roleGrant'] ?? []);
            $this->assertArrayHasKey('updated', $types['integrationKey'] ?? []);
            $this->assertArrayHasKey('updated', $types['rolePermissionApart'] ?? []);
        } finally {
            DB::rollBack();
        }
        $this->assertTrue(Schema::hasColumn('areas', 'parent_id'));
    }

    /**
     * Put the tables back as they stood before the migration: the shops, each table's shop, the mark of
     * an outside door, and none of the new columns.
     */
    private function putBackTheShops(): void
    {
        DB::statement('ALTER TABLE areas DROP CONSTRAINT areas_not_inside_itself');
        DB::statement('ALTER TABLE areas DROP CONSTRAINT areas_address_whole');
        DB::statement('ALTER TABLE areas DROP COLUMN parent_id, DROP COLUMN address_line_1, DROP COLUMN address_line_2, DROP COLUMN address_line_3, DROP COLUMN address_city, DROP COLUMN address_region, DROP COLUMN address_postal_code, DROP COLUMN address_country');
        DB::statement('ALTER TABLE hardware DROP COLUMN added_for_area_id');
        DB::statement('CREATE TABLE shops (id bigserial PRIMARY KEY, public_id text NOT NULL UNIQUE, name text NOT NULL, retired_at timestamptz(6), created_at timestamptz(6), updated_at timestamptz(6))');
        DB::statement('ALTER TABLE areas ADD COLUMN outside_door boolean NOT NULL DEFAULT false');
        foreach (['areas', 'tools', 'hardware'] as $table) {
            DB::statement("ALTER TABLE {$table} ADD COLUMN shop_id bigint, ADD CONSTRAINT {$table}_shop_id_foreign FOREIGN KEY (shop_id) REFERENCES shops (id)");
        }
    }
}
