<?php

declare(strict_types=1);

namespace Tests\Unit\Imports;

use App\Services\Imports\ImportedCertifications;
use Database\Fixtures\Samples\CertificationSamples;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The rule that finds the area a certification made for a source's group is managed from (docs/design.md
 * CERT-12): the part of the group's name before the first dash, then the part after it, each matched to an
 * area's name without regard to case or spacing; a part that matches no area, or two, gives none.
 */
final class CertificationAreaRuleTest extends TestCase
{
    /**
     * Each case: the group's name and the row key of the area it gives, or null, among the same areas.
     *
     * @return array<string, array{0: string, 1: ?int}>
     */
    public static function cases(): array
    {
        return [
            'the part before the dash first' => ['Wood Shop - Laser Room', 1],
            'then the part after' => ['Orientation - Laser Room', 2],
            'case and spacing ignored' => ['  wood   SHOP -  '.CertificationSamples::CERTIFICATIONS['tableSaw'][0], 1],
            'a name with no dash' => ['laser room', 2],
            'no area' => ['Front door - Steward', null],
            'two areas of one name give none' => ['Metal Shop - Welder', null],
            'two of one name then one after' => ['Metal Shop - Wood Shop', 1],
        ];
    }

    #[DataProvider('cases')]
    public function test_the_area_a_groups_name_holds(string $groupName, ?int $area): void
    {
        $areas = [1 => 'Wood Shop', 2 => 'Laser  room', 3 => 'Metal shop', 4 => 'METAL SHOP'];

        $this->assertSame($area, ImportedCertifications::areaNamed($groupName, $areas));
    }
}
