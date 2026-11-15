<?php

declare(strict_types=1);

namespace App\Http\Resources\Hardware;

use App\Enums\Hardware\HardwarePlaceKind;
use App\Support\PublicId;

/**
 * Where a piece of hardware is placed (docs/design.md D38): a tool, an area or an event, named by its
 * id and its name together.
 */
final readonly class HardwarePlace
{
    /**
     * @param  HardwarePlaceKind  $kind  What it is placed at.
     * @param  PublicId  $id  The id of that tool, area or event.
     * @param  string  $name  Its name.
     */
    public function __construct(
        public HardwarePlaceKind $kind,
        public PublicId $id,
        public string $name,
    ) {}
}
