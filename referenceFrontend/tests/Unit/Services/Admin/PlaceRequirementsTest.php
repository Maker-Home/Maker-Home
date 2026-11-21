<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Admin;

use App\ApiClient\ApiClient;
use App\ApiClient\AreaSummary;
use App\ApiClient\CertificationSummary;
use App\ApiClient\HardwareLocationType;
use App\ApiClient\PlaceRequirement;
use App\Services\Admin\PlaceRequirements;
use App\Support\Admin\PlaceShown;
use PHPUnit\Framework\TestCase;
use Tests\Feature\Admin\PlaceScreensTest;
use Tests\Support\ScriptedApi;

/**
 * What a place requires, as its Requires card sets it: its own requirements are told apart from those an
 * area above marks as required, and setting the list sends the place's own whole, a tool's as ids and an
 * area's each with whether it is required, never one from above.
 */
final class PlaceRequirementsTest extends TestCase
{
    public function test_a_places_own_requirements_are_told_apart_from_those_from_above(): void
    {
        $place = self::place(HardwareLocationType::Area, [
            new PlaceRequirement(new CertificationSummary('CertCertCertCertCert01', '"r3a53782f1b0be6fe406493f9d6502dfb"', 'Shop safety'), false, null),
            new PlaceRequirement(new CertificationSummary('CertCertCertCertCert02', '"r633d5f697bae12f57d9099cb32ac7cf3"', 'Orientation'), true, new AreaSummary('AreaAreaAreaAreaArea01', '"rb12ac554bc0f052fa7b01408f4980e33"', 'Main building')),
            new PlaceRequirement(new CertificationSummary('CertCertCertCertCert03', '"rf3e23095ba37d993158ad368980d3d55"', 'Table saw'), true, null),
        ]);

        $this->assertSame(['CertCertCertCertCert01' => false, 'CertCertCertCertCert03' => true], PlaceRequirements::own($place));
        $this->assertSame(['Shop safety', 'Table saw'], array_map(static fn (PlaceRequirement $one): string => $one->certification->name, PlaceRequirements::ownRows($place)));
        $this->assertSame(['Orientation'], array_map(static fn (PlaceRequirement $one): string => $one->certification->name, PlaceRequirements::fromAbove($place)));
        $this->assertSame([], PlaceRequirements::own(self::place(HardwareLocationType::Tool, null)), 'A read that left them out lists none.');
    }

    public function test_setting_sends_a_tools_ids_and_an_areas_marks_and_names_the_operation_and_its_record(): void
    {
        $api = new ScriptedApi;
        $tool = PlaceScreensTest::tool('laser', 'Laser cutter');
        $area = PlaceScreensTest::area('main', 'Main building');
        $api->answer('PUT', '/api/v1/tools/'.$tool['id'].'/requirements', 200, $tool);
        $api->answer('PUT', '/api/v1/areas/'.$area['id'].'/requirements', 200, $area);
        $requirements = new PlaceRequirements(new ApiClient($api));

        $requirements->setRequirements(HardwareLocationType::Tool, $tool['id'], ['CertCertCertCertCert01' => true, 'CertCertCertCertCert02' => false], $tool['etag']);
        $requirements->setRequirements(HardwareLocationType::Area, $area['id'], ['CertCertCertCertCert01' => false, 'CertCertCertCertCert02' => true], $area['etag']);

        $this->assertSame(['certificationIds' => ['CertCertCertCertCert01', 'CertCertCertCertCert02']], $api->callsTo('PUT', '/api/v1/tools/'.$tool['id'].'/requirements')[0]['body']);
        $this->assertSame(['certifications' => [['certificationId' => 'CertCertCertCertCert01', 'required' => false], ['certificationId' => 'CertCertCertCertCert02', 'required' => true]]],
            $api->callsTo('PUT', '/api/v1/areas/'.$area['id'].'/requirements')[0]['body']);
        $this->assertSame('setToolRequirements', PlaceRequirements::operation(HardwareLocationType::Tool));
        $this->assertSame('setAreaRequirements', PlaceRequirements::operation(HardwareLocationType::Area));
        $this->assertSame(['areaId' => 'AreaAreaAreaAreaArea01'], PlaceRequirements::pathParameters(HardwareLocationType::Area, 'AreaAreaAreaAreaArea01'));
    }

    /**
     * A place as the pages draw it, in service, with the requirements given.
     *
     * @param  HardwareLocationType  $type  A tool or an area.
     * @param  ?list<PlaceRequirement>  $requirements  Its requirements; null where the read left them out.
     */
    private static function place(HardwareLocationType $type, ?array $requirements): PlaceShown
    {
        return new PlaceShown($type, 'PlacePlacePlacePlace01', 'Wood shop', null, null, null, true, null, null, null, null, false, $requirements);
    }
}
