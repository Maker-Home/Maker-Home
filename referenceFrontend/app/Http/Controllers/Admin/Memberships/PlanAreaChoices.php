<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\HardwareLocationType;
use App\ApiClient\Plan;
use App\ApiClient\Reference;
use App\ApiClient\Refusal;
use App\Services\Admin\Places;
use App\Support\Admin\AreaTree;
use App\Support\Admin\PlaceShown;

/**
 * The areas the group Areas of a plan's form names: each area the list gives the person, which gives none
 * retired, as their tree, then each area the plan grants that the list does not give (MEM-3, ACC-16).
 *
 * An area the list does not give is named as the plan's answer names it, marked retired where the list of
 * the retired ones, read only then, gives it. The line of pills draws those the plan grants, so a save,
 * which sends the list whole, keeps a retired one.
 */
final readonly class PlanAreaChoices
{
    /**
     * @param  Places  $places  The areas.
     */
    public function __construct(private Places $places) {}

    /**
     * The areas to tick, as their tree: those not retired; then those the plan grants that the list did not
     * give, a retired one marked so.
     *
     * @param  ?Plan  $plan  The plan, as read; null for a new one.
     * @return list<array{id: string, name: string, depth: int, retired: bool}>|Refusal The refusal of listAreas.
     */
    public function around(?Plan $plan): array|Refusal
    {
        $areas = $this->places->all(HardwareLocationType::Area);
        if ($areas instanceof Refusal) {
            return $areas;
        }

        $granted = $plan === null ? [] : $plan->areas;
        $listed = array_column(array_map(static fn (PlaceShown $area): array => [$area->id, true], $areas), 1, 0);
        $retired = [];
        if (array_filter($granted, static fn (Reference $area): bool => ! isset($listed[$area->id])) !== []) {
            // An area granted that the list does not give may be retired since: the retired ones are read to mark it.
            $read = $this->places->all(HardwareLocationType::Area, true);
            $retired = $read instanceof Refusal ? [] : array_column(array_map(static fn (PlaceShown $area): array => [$area->id, true], $read), 1, 0);
        }

        return self::choices($granted, $areas, $retired);
    }

    /**
     * The areas a plan grants as ticks of their own, for a group the person may not change: no tree, since
     * the list of areas is not read.
     *
     * @param  ?Plan  $plan  The plan, as read; null for a new one.
     * @return list<array{id: string, name: string, depth: int, retired: bool}>
     */
    public static function grantedOnly(?Plan $plan): array
    {
        return array_map(static fn (Reference $area): array => ['id' => $area->id, 'name' => $area->name, 'depth' => 0, 'retired' => false], $plan === null ? [] : $plan->areas);
    }

    /**
     * The ticks, from the areas granted and the areas listed.
     *
     * @param  list<Reference>  $grantedAreas  The areas the plan grants.
     * @param  list<PlaceShown>  $areas  The areas the person may see, none retired.
     * @param  array<string, true>  $retired  The retired areas the person may see, by id.
     * @return list<array{id: string, name: string, depth: int, retired: bool}>
     */
    private static function choices(array $grantedAreas, array $areas, array $retired): array
    {
        $granted = [];
        foreach ($grantedAreas as $area) {
            $granted[$area->id] = $area->name;
        }
        $rows = [];
        foreach (AreaTree::of($areas)->rows as ['area' => $area, 'depth' => $depth]) {
            $rows[$area->id] = ['id' => $area->id, 'name' => $area->name, 'depth' => $depth, 'retired' => false];
        }
        foreach ($granted as $id => $name) {
            $rows[$id] ??= ['id' => $id, 'name' => $name, 'depth' => 0, 'retired' => isset($retired[$id])];
        }

        return array_values($rows);
    }
}
