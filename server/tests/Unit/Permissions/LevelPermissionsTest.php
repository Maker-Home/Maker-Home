<?php

declare(strict_types=1);

namespace Tests\Unit\Permissions;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Permissions\CatalogueLevel;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\LevelPermissions;
use PHPUnit\Framework\TestCase;

/**
 * What a level includes is what the designed contract's catalogue says (docs/design.md PRM-2, D58):
 * each area's level includes exactly the permissions of that area at that level or below, a permission
 * that stands apart is held only by name, and one at none is held by no role.
 */
final class LevelPermissionsTest extends TestCase
{
    /** @var array<string, array{area: string, level: string}> */
    private static array $catalogue;

    /** @var list<string> */
    private static array $levels;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        $contract = json_decode((string) file_get_contents(dirname(__DIR__, 4).'/api/openapi.json'), true, 512, JSON_THROW_ON_ERROR);
        self::$catalogue = $contract['x-catalogues']['permissions'];
        self::$levels = $contract['components']['schemas']['level']['enum'];
    }

    public function test_each_level_of_each_area_includes_the_catalogue_s_permissions_at_or_below_it(): void
    {
        $ladder = ['view' => 1, 'work' => 2, 'manage' => 3];
        $this->assertSame(['none', 'view', 'work', 'manage'], self::$levels);
        foreach (Area::cases() as $area) {
            foreach (Level::cases() as $level) {
                $expected = [];
                foreach (self::$catalogue as $key => $row) {
                    $at = $ladder[$row['level']] ?? null;
                    if ($row['area'] === $area->value && $at !== null && $at <= ($ladder[$level->value] ?? 0)) {
                        $expected[] = $key;
                    }
                }
                $this->assertSame($expected, $this->keys(LevelPermissions::includedBy($area, $level)), "{$area->value} at {$level->value}");
            }
        }
    }

    public function test_where_each_permission_sits_is_the_catalogue_s(): void
    {
        foreach (Permission::cases() as $permission) {
            $this->assertSame(self::$catalogue[$permission->value]['level'], CatalogueLevel::of($permission)->value, $permission->value);
            $this->assertSame(self::$catalogue[$permission->value]['level'] === 'apart', LevelPermissions::standsApart($permission), $permission->value);
        }
    }

    public function test_a_role_gives_its_levels_and_only_the_permissions_apart_it_carries(): void
    {
        $everything = AreaLevels::everywhere(Level::Manage);
        $given = $this->keys(LevelPermissions::givenBy($everything, [Permission::SystemGlobalAdmin, Permission::MembersPersonView]));

        foreach (self::$catalogue as $key => $row) {
            $expected = in_array($row['level'], ['view', 'work', 'manage'], true) || $key === Permission::SystemGlobalAdmin->value;
            $this->assertSame($expected, in_array($key, $given, true), $key);
        }
        $this->assertSame([], LevelPermissions::givenBy(AreaLevels::everywhere(Level::None), []));
    }

    public function test_a_role_has_a_level_in_every_area_and_no_other(): void
    {
        $levels = AreaLevels::everywhere(Level::View)->all();
        unset($levels['money']);

        $this->expectException(\InvalidArgumentException::class);
        new AreaLevels($levels);
    }

    /**
     * The keys of some permissions.
     *
     * @param  list<Permission>  $permissions  The permissions.
     * @return list<string>
     */
    private function keys(array $permissions): array
    {
        return array_map(static fn (Permission $permission): string => $permission->value, $permissions);
    }
}
