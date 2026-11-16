<?php

declare(strict_types=1);

namespace App\Http\Resources\Areas;

use App\Models\Areas\Area;
use App\Support\PublicId;

/**
 * An area named in another record's answer (docs/design.md ACC-29), as the area a tool stands in: its
 * id and its name together.
 */
final readonly class AreaSummary
{
    /**
     * @param  PublicId  $id  The area's id.
     * @param  string  $name  Its name.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
    ) {}

    /**
     * The summary of an area; null for none.
     *
     * @param  ?Area  $area  The area, saved; null for none.
     */
    public static function of(?Area $area): ?self
    {
        return $area === null ? null : new self($area->publicId(), $area->name);
    }
}
