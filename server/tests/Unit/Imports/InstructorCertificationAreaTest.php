<?php

declare(strict_types=1);

namespace Tests\Unit\Imports;

use App\Support\Imports\InstructorCertificationArea;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The area the certification of a class's teachers starts in (docs/design.md MIG-2, CERT-11): the area the
 * category area map names for the first of the class's categories it names an area in use for; else the one
 * area the certifications the class grants share; else none.
 */
final class InstructorCertificationAreaTest extends TestCase
{
    /**
     * Each case: the class's categories, the areas of what it grants, and the area it gives, or null.
     *
     * @return array<string, array{0: list<string>, 1: list<?int>, 2: ?int}>
     */
    public static function cases(): array
    {
        return [
            'the first category the map names an area for' => [['Ceramics', ' WELDING ', 'Laser'], [3], 1],
            'a map miss then the shared area' => [['Ceramics', 'Retired'], [3, null, 3], 3],
            'neither: the map misses and what it grants is in two areas' => [['Unmapped'], [3, 4], null],
        ];
    }

    /**
     * @param  list<string>  $categories  The class's categories.
     * @param  list<?int>  $granted  The areas of what it grants.
     * @param  ?int  $area  The area it gives.
     */
    #[DataProvider('cases')]
    public function test_the_area_it_starts_in(array $categories, array $granted, ?int $area): void
    {
        $map = ['welding' => 'weldingArea', 'laser' => 'laserArea', 'ceramics' => null, 'retired' => 'retiredArea'];
        $inUse = ['weldingArea' => 1, 'laserArea' => 2];

        $this->assertSame($area, InstructorCertificationArea::of($map, $categories, $granted, static fn (string $id): ?int => $inUse[$id] ?? null));
    }
}
