<?php

/*
 * Shops are folded into areas, and areas nest (docs/design.md D284, D285, ACC-29, HW-10). An area is the
 * one record for a place that access is controlled to. It sits inside one other area or inside none, and
 * one inside none is a building or a site.
 *
 * areas gains parent_id, the area it sits inside, null at the top, and its own postal address: the seven
 * columns a person's has, all null or whole. The mark of an outside door, outside_door, is dropped: it
 * ruled nothing. tools loses shop_id, and a tool belongs to the area it stood in or to none. hardware's
 * shop_id becomes added_for_area_id, the area it was added for.
 *
 * Every row is moved as it stands, and nothing asks anyone's judgment:
 * - a shop becomes an area at the top with the shop's public id, its name and when it was retired, with
 *   no address and in service;
 * - an area that named a shop goes inside the area that shop became, and one that named none stays at
 *   the top;
 * - a tool keeps the area it stood in. With a shop and no area it goes into the area its shop became;
 *   with neither it stays in no area. A tool that named one shop and stood in an area of another, or of
 *   none, keeps its area, as hardware follows its location: the steward of the shop it named no longer
 *   reaches it, and each such tool is logged with the shop it named;
 * - the shop hardware was added for becomes the area that shop became;
 * - a holding limited to a shop is limited to the area that shop became, whose public id it already holds;
 * - a key, or a role, given a shop's permission is given the area's permission of the same level.
 * An access record and the trail's entries of a shop are left as they are. The old facts are read first
 * and the old columns dropped, so each record is then written in its new shape, through its own audit
 * path, as the system's doing. The table shops is dropped last, and the answers kept for a repeat of the
 * operations whose shape changed are forgotten.
 *
 * Like every column of a record table, none has a default (R51), and the new references act on nothing.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Models\Areas\Area;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Permissions\RoleGrant;
use App\Models\Tools\Tool;
use App\Support\Audit\Actor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Psr\Log\LoggerInterface;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'migration:shopsIntoAreas';

    /** The columns of an area's own address. */
    private const array ADDRESS_COLUMNS = ['address_line_1', 'address_line_2', 'address_line_3', 'address_city', 'address_region', 'address_postal_code', 'address_country'];

    /** Each permission of a shop, and the area's permission of the same level. */
    private const array PERMISSIONS = [
        'access.shop.view' => 'access.area.view',
        'access.shop.manage' => 'access.area.manage',
    ];

    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = ['createShop', 'createArea', 'createTool', 'addHardware'];

    /**
     * Add the new columns, move every row, then drop the old columns and the shops.
     */
    public function up(): void
    {
        Schema::table('areas', function (Blueprint $table): void {
            $table->foreignId('parent_id')->nullable()->constrained('areas');
            foreach (self::ADDRESS_COLUMNS as $column) {
                $table->text($column)->nullable();
            }
            $table->index('parent_id');
            $table->dropColumn('outside_door');
        });
        Schema::table('hardware', function (Blueprint $table): void {
            $table->foreignId('added_for_area_id')->nullable()->constrained('areas');
            $table->index('added_for_area_id');
        });

        $shops = array_values(DB::table('shops')->orderBy('id')->get(['id', 'public_id', 'name', 'retired_at'])->all());
        $areasOfShops = DB::table('areas')->whereNotNull('shop_id')->orderBy('id')->pluck('shop_id', 'id')->all();
        $tools = array_values(DB::table('tools')->whereNotNull('tools.shop_id')->leftJoin('areas', 'areas.id', '=', 'tools.area_id')->join('shops', 'shops.id', '=', 'tools.shop_id')
            ->orderBy('tools.id')->get(['tools.id', 'tools.public_id', 'tools.shop_id', 'tools.area_id', 'areas.shop_id as area_shop_id', 'shops.public_id as shop_public_id', 'shops.name as shop_name'])->all());
        $hardwareOfShops = DB::table('hardware')->whereNotNull('shop_id')->orderBy('id')->pluck('shop_id', 'id')->all();
        foreach (['tools', 'areas', 'hardware'] as $records) {
            Schema::table($records, function (Blueprint $table): void {
                $table->dropConstrainedForeignId('shop_id');
            });
        }

        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, function () use ($shops, $areasOfShops, $tools, $hardwareOfShops): void {
            $areaOfShop = $this->shopsAsAreas($shops);
            $this->areasInside($areasOfShops, $areaOfShop);
            $this->toolsInAreas($tools, $areaOfShop);
            $this->hardwareAddedFor($hardwareOfShops, $areaOfShop);
            $this->holdings();
            $this->permissions();
        });
        Schema::drop('shops');

        DB::statement('ALTER TABLE areas ADD CONSTRAINT areas_not_inside_itself CHECK (parent_id IS NULL OR parent_id <> id)');
        DB::statement('ALTER TABLE areas ADD CONSTRAINT areas_address_whole CHECK ((address_line_1 IS NULL) = (address_city IS NULL) AND (address_line_1 IS NULL) = (address_region IS NULL) AND (address_line_1 IS NULL) = (address_postal_code IS NULL) AND (address_line_1 IS NULL) = (address_country IS NULL) AND (address_line_1 IS NOT NULL OR (address_line_2 IS NULL AND address_line_3 IS NULL)))');
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }

    /**
     * Make an area at the top of each shop, with its public id, its name and when it was retired.
     *
     * @param  list<object>  $shops  The shops' rows.
     * @return array<int, int> The row key of each shop's area, by the shop's row key.
     */
    private function shopsAsAreas(array $shops): array
    {
        $areaOfShop = [];
        foreach ($shops as $shop) {
            /** @var object{id: int|string, public_id: string, name: string, retired_at: ?string} $shop */
            $area = new Area([
                'name' => $shop->name,
                'parent_id' => null,
                ...array_fill_keys(self::ADDRESS_COLUMNS, null),
                'out_of_service_reason' => null,
                'out_of_service_since' => null,
                'out_of_service_by_person_id' => null,
                'retired_at' => $shop->retired_at,
            ]);
            $area->public_id = $shop->public_id;
            $area->save();
            $areaOfShop[(int) $shop->id] = $area->id;
        }

        return $areaOfShop;
    }

    /**
     * Put each area that named a shop inside the area that shop became.
     *
     * @param  array<int|string, int|string>  $areasOfShops  The shop each area named, by the area's row key.
     * @param  array<int, int>  $areaOfShop  Each shop's area, by the shop's row key.
     */
    private function areasInside(array $areasOfShops, array $areaOfShop): void
    {
        foreach ($areasOfShops as $key => $shop) {
            $area = (new Area)->newQuery()->whereKey((int) $key)->sole();
            $area->parent_id = $areaOfShop[(int) $shop];
            $area->save();
        }
    }

    /**
     * Put each tool with a shop and no area into its shop's area, and log each tool whose area is not of
     * the shop it named.
     *
     * @param  list<object>  $tools  Each tool that named a shop, with the shop of its area and the shop's id and name.
     * @param  array<int, int>  $areaOfShop  Each shop's area, by the shop's row key.
     */
    private function toolsInAreas(array $tools, array $areaOfShop): void
    {
        foreach ($tools as $row) {
            /** @var object{id: int|string, public_id: string, shop_id: int|string, area_id: int|string|null, area_shop_id: int|string|null, shop_public_id: string, shop_name: string} $row */
            if ($row->area_id === null) {
                $tool = (new Tool)->newQuery()->whereKey((int) $row->id)->sole();
                $tool->area_id = $areaOfShop[(int) $row->shop_id];
                $tool->save();

                continue;
            }
            if ($row->area_shop_id === null || (int) $row->area_shop_id !== (int) $row->shop_id) {
                app(LoggerInterface::class)->warning('A tool keeps its area, outside the shop it named', ['toolId' => $row->public_id, 'shopId' => $row->shop_public_id, 'shop' => $row->shop_name]);
            }
        }
    }

    /**
     * Give each piece of hardware added for a shop the area that shop became.
     *
     * @param  array<int|string, int|string>  $hardwareOfShops  The shop each piece was added for, by the piece's row key.
     * @param  array<int, int>  $areaOfShop  Each shop's area, by the shop's row key.
     */
    private function hardwareAddedFor(array $hardwareOfShops, array $areaOfShop): void
    {
        foreach ($hardwareOfShops as $key => $shop) {
            $hardware = (new Hardware)->newQuery()->whereKey((int) $key)->sole();
            $hardware->added_for_area_id = $areaOfShop[(int) $shop];
            $hardware->save();
        }
    }

    /**
     * Limit each holding limited to a shop to the area of the same id.
     */
    private function holdings(): void
    {
        foreach ((new RoleGrant)->newQuery()->where('limit_type', 'shop')->orderBy('id')->get() as $grant) {
            $grant->limit_type = 'area';
            $grant->save();
        }
    }

    /**
     * Give each key, and each role, given a shop's permission the area's of the same level.
     */
    private function permissions(): void
    {
        $shopPermissions = array_keys(self::PERMISSIONS);
        foreach ((new IntegrationKey)->newQuery()->orderBy('id')->get() as $key) {
            if (array_intersect($key->permissions, $shopPermissions) === []) {
                continue;
            }
            $key->permissions = array_values(array_unique(array_map(static fn (string $permission): string => self::PERMISSIONS[$permission] ?? $permission, $key->permissions)));
            $key->save();
        }
        foreach (DB::table('role_permissions_apart')->whereIn('permission', $shopPermissions)->orderBy('id')->get(['id', 'role_id', 'permission']) as $apart) {
            /** @var object{id: int, role_id: int, permission: string} $apart */
            $area = self::PERMISSIONS[$apart->permission];
            if (DB::table('role_permissions_apart')->where('role_id', $apart->role_id)->where('permission', $area)->exists()) {
                DB::table('role_permissions_apart')->where('id', $apart->id)->delete();

                continue;
            }
            DB::table('role_permissions_apart')->where('id', $apart->id)->update(['permission' => $area]);
        }
    }
};
