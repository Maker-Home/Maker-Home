<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\PostalAddress;

/**
 * The areas drawn as their tree (docs/design.md D285): each area under the area it is inside, by name at
 * each level, the way the Areas page and every list of areas to choose from draw them. An area whose
 * parent is not among those given, such as the area of a steward whose building they may not see, is
 * drawn at the top.
 */
final readonly class AreaTree
{
    /**
     * @param  list<array{area: PlaceShown, depth: int}>  $rows  Each area and how deep it is drawn, 0 at the top, in the order drawn.
     */
    public function __construct(public array $rows) {}

    /**
     * The tree of some areas.
     *
     * @param  list<PlaceShown>  $areas  The areas, in any order.
     */
    public static function of(array $areas): self
    {
        $ids = array_flip(array_map(static fn (PlaceShown $area): string => $area->id, $areas));
        $children = [];
        foreach ($areas as $area) {
            $parent = $area->area?->id;
            $children[$parent !== null && isset($ids[$parent]) ? $parent : ''][] = $area;
        }
        $rows = [];
        $draw = static function (string $parent, int $depth) use (&$draw, &$rows, $children): void {
            $under = $children[$parent] ?? [];
            usort($under, static fn (PlaceShown $one, PlaceShown $other): int => [mb_strtolower($one->name), $one->id] <=> [mb_strtolower($other->name), $other->id]);
            foreach ($under as $area) {
                $rows[] = ['area' => $area, 'depth' => $depth];
                if ($depth < 8) {
                    $draw($area->id, $depth + 1);
                }
            }
        };
        $draw('', 0);

        return new self($rows);
    }

    /**
     * The tree without one area and everything inside it, and without the retired ones: what that area
     * may go inside.
     *
     * @param  ?string  $id  The area left out with what is inside it; null to leave out only the retired.
     */
    public function choicesFor(?string $id): self
    {
        $rows = [];
        $skipBelow = null;
        foreach ($this->rows as $row) {
            if ($skipBelow !== null && $row['depth'] > $skipBelow) {
                continue;
            }
            $skipBelow = null;
            if ($row['area']->id === $id) {
                $skipBelow = $row['depth'];

                continue;
            }
            if (! $row['area']->retired) {
                $rows[] = $row;
            }
        }

        return new self($rows);
    }

    /**
     * The places a piece of hardware may be at, as one choice: each area as drawn here, with the tools
     * that belong to it beneath it, a step further in and by name, and after the tree the tools of no
     * area drawn here, by name.
     *
     * @param  list<PlaceShown>  $tools  The tools to offer, in any order.
     * @return list<array{place: PlaceShown, depth: int}> Each place and how deep it is drawn, 0 at the top, in the order drawn.
     */
    public function withTools(array $tools): array
    {
        usort($tools, static fn (PlaceShown $one, PlaceShown $other): int => [mb_strtolower($one->name), $one->id] <=> [mb_strtolower($other->name), $other->id]);
        $toolsOf = [];
        foreach ($tools as $tool) {
            $toolsOf[$tool->area->id ?? ''][] = $tool;
        }
        $places = [];
        foreach ($this->rows as ['area' => $area, 'depth' => $depth]) {
            $places[] = ['place' => $area, 'depth' => $depth];
            foreach ($toolsOf[$area->id] ?? [] as $tool) {
                $places[] = ['place' => $tool, 'depth' => $depth + 1];
            }
            unset($toolsOf[$area->id]);
        }
        foreach ($toolsOf as $left) {
            foreach ($left as $tool) {
                $places[] = ['place' => $tool, 'depth' => 0];
            }
        }

        return $places;
    }

    /**
     * Whether the Areas page draws an area's address: where it differs from the address of the area it is
     * inside, or where that area is not among those drawn, so a room that takes its building's address
     * does not repeat it on every row.
     *
     * @param  PlaceShown  $area  The area.
     */
    public function addressShown(PlaceShown $area): bool
    {
        $parent = $area->area === null ? null : $this->find($area->area->id);

        return $parent === null || ! self::sameAddress($parent->address, $area->address);
    }

    /**
     * Whether two addresses in force are the same, line by line; two areas with none are the same.
     *
     * @param  ?PostalAddress  $one  The one.
     * @param  ?PostalAddress  $other  The other.
     */
    private static function sameAddress(?PostalAddress $one, ?PostalAddress $other): bool
    {
        if ($one === null || $other === null) {
            return $one === $other;
        }

        return [$one->lines, $one->city, $one->region, $one->postalCode, $one->country] === [$other->lines, $other->city, $other->region, $other->postalCode, $other->country];
    }

    /**
     * The area by its id among those drawn; null where it is not.
     *
     * @param  string  $id  Its id.
     */
    public function find(string $id): ?PlaceShown
    {
        foreach ($this->rows as $row) {
            if ($row['area']->id === $id) {
                return $row['area'];
            }
        }

        return null;
    }
}
