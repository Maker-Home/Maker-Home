<?php

declare(strict_types=1);

namespace App\Support\Imports;

/**
 * The area the certification of a class's teachers starts in (docs/design.md MIG-2, CERT-11): the area the
 * category area map names for the first of the class's categories, in the class's order of them, that it
 * names an area in use for; where it names none, the area the certifications the class grants share, one
 * area where every one of them that has an area is in it; else none, the whole organization's.
 */
final readonly class InstructorCertificationArea
{
    /**
     * Work the area out.
     *
     * @param  array<array-key, mixed>  $entries  The map's entries for the source, each category's name to an area's public id or null.
     * @param  list<string>  $categoryNames  The names of the class's categories, in the class's order of them.
     * @param  list<?int>  $grantedAreaKeys  The row key of the area of each certification the class grants; null for one with none.
     * @param  \Closure(string): ?int  $areaKey  The row key of the area in use a public id names; null where it names none.
     * @return ?int The area's row key; null for none.
     */
    public static function of(array $entries, array $categoryNames, array $grantedAreaKeys, \Closure $areaKey): ?int
    {
        $named = [];
        foreach ($entries as $category => $areaId) {
            $named[ImportSettings::tagCompared((string) $category)] = $areaId;
        }
        foreach ($categoryNames as $category) {
            $areaId = $named[ImportSettings::tagCompared($category)] ?? null;
            $key = is_string($areaId) ? $areaKey($areaId) : null;
            if ($key !== null) {
                return $key;
            }
        }
        $shared = array_values(array_unique(array_filter($grantedAreaKeys, static fn (?int $key): bool => $key !== null)));

        return count($shared) === 1 ? $shared[0] : null;
    }
}
