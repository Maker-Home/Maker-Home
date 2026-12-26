<?php

declare(strict_types=1);

namespace App\Http\Resources\Hardware;

use App\Enums\Hardware\HardwareLocationType;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * Where a piece of hardware is located (HW-5, HW-11): a tool or an area, named by its id
 * and its name together.
 */
#[Example(['type' => 'tool', 'id' => 'Bs5kD8tL', 'name' => 'CNC router'])]
final readonly class HardwareLocation
{
    /**
     * @param  HardwareLocationType  $type  What type of thing it is located at.
     * @param  PublicId  $id  The id of that tool or area.
     * @param  string  $name  Its name.
     */
    public function __construct(
        public HardwareLocationType $type,
        public PublicId $id,
        public string $name,
    ) {}
}
