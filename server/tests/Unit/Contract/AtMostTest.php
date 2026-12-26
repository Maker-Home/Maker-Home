<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Services\Contract\TypeSchemas;
use App\Support\Contract\AtMost;
use App\Support\Contract\ContractError;
use App\Support\Contract\ContractFrame;
use App\Support\Contract\SchemaRegistry;
use Tests\TestCase;
use Tests\Unit\Contract\Samples\SketchCappedTitle;
use Tests\Unit\Contract\Samples\SketchRack;
use Tests\Unit\Contract\Samples\SketchType;

/** A list field states its cap, which the contract writes as its `maxItems` (API-5). */
final class AtMostTest extends TestCase
{
    public function test_a_cap_is_written_by_a_number_a_catalogue_s_count_and_both_added_up(): void
    {
        $registry = new SchemaRegistry(ContractFrame::SCHEMAS);
        $this->app->make(TypeSchemas::class)->resource(SketchRack::class, $registry);
        $rack = $registry->all()['sketchRack']['properties'];

        $this->assertSame(3, $rack['titles']['maxItems']);
        $this->assertSame(count(SketchType::cases()), $rack['types']['maxItems'], 'A list that may be null states its cap too.');
        $this->assertSame(['array', 'null'], $rack['types']['type']);
        $this->assertSame(4, $rack['hooks']['maxItems']);
        $this->assertArrayNotHasKey('maxItems', $rack['notes']);
    }

    public function test_a_cap_on_a_field_that_is_no_list_stops_the_generator(): void
    {
        $this->expectException(ContractError::class);
        $this->expectExceptionMessage('a cap of its items is declared on a list alone');

        $this->app->make(TypeSchemas::class)->resource(SketchCappedTitle::class, new SchemaRegistry(ContractFrame::SCHEMAS));
    }

    public function test_a_part_that_names_no_enum_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new AtMost(1, 'NoSuchCatalogue')->count();
    }
}
