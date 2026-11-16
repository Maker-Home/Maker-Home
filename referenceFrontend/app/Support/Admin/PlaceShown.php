<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\AccessArea;
use App\ApiClient\AreaSummary;
use App\ApiClient\Hardware;
use App\ApiClient\HardwareLocationType;
use App\ApiClient\ShopSummary;
use App\ApiClient\Tool;

/**
 * A tool or an area as the admin pages draw it (docs/design.md ACC-29, ACC-12): the two records have the
 * same facts but one each, so the Tools page and the Areas page, and a tool's page and an area's, share
 * one template. A tool names the area it stands in; an area says whether it is an outside door.
 */
final readonly class PlaceShown
{
    /**
     * @param  HardwareLocationType  $type  Whether it is a tool or an area.
     * @param  string  $id  Its id.
     * @param  string  $name  Its name.
     * @param  ?ShopSummary  $shop  The shop it belongs to; null for none.
     * @param  ?AreaSummary  $area  For a tool, the area it stands in; null for none, and for an area.
     * @param  ?bool  $outsideDoor  For an area, whether it is an outside door; null for a tool.
     * @param  bool  $inService  Whether it is in service.
     * @param  ?string  $outOfServiceReason  The reason of its mark; null while in service.
     * @param  ?\DateTimeImmutable  $outOfServiceSince  When the mark was made; null while in service.
     * @param  ?list<Hardware>  $hardware  The hardware located there, where the API gave it; null otherwise.
     * @param  bool  $retired  Whether it is retired.
     */
    public function __construct(
        public HardwareLocationType $type,
        public string $id,
        public string $name,
        public ?ShopSummary $shop,
        public ?AreaSummary $area,
        public ?bool $outsideDoor,
        public bool $inService,
        public ?string $outOfServiceReason,
        public ?\DateTimeImmutable $outOfServiceSince,
        public ?array $hardware,
        public bool $retired,
    ) {}

    /**
     * A tool as the pages draw it.
     *
     * @param  Tool  $tool  The tool, as the API answered it.
     */
    public static function ofTool(Tool $tool): self
    {
        return new self(HardwareLocationType::Tool, $tool->id, $tool->name, $tool->shop, $tool->area, null, $tool->inService, $tool->outOfServiceReason, $tool->outOfServiceSince, self::pieces($tool->hardware), $tool->retiredAt !== null);
    }

    /**
     * An area as the pages draw it.
     *
     * @param  AccessArea  $area  The area, as the API answered it.
     */
    public static function ofArea(AccessArea $area): self
    {
        return new self(HardwareLocationType::Area, $area->id, $area->name, $area->shop, null, $area->outsideDoor, $area->inService, $area->outOfServiceReason, $area->outOfServiceSince, self::pieces($area->hardware), $area->retiredAt !== null);
    }

    /**
     * The pieces of hardware the API gave, each of its type.
     *
     * @param  ?array<mixed>  $hardware  As the client read it; null where it was left out.
     * @return ?list<Hardware>
     */
    private static function pieces(?array $hardware): ?array
    {
        return $hardware === null ? null : array_values(array_filter($hardware, static fn (mixed $piece): bool => $piece instanceof Hardware));
    }
}
