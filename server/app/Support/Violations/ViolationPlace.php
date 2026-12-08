<?php

declare(strict_types=1);

namespace App\Support\Violations;

use App\Models\Areas\Area;
use App\Models\Tools\Tool;

/**
 * Where a violation happened (docs/design.md VIO-2, VIO-9, ACC-29): one area, one tool, or nowhere named.
 */
final readonly class ViolationPlace
{
    /**
     * @param  ?Area  $area  The area; null where it names a tool or nothing.
     * @param  ?Tool  $tool  The tool; null where it names an area or nothing.
     *
     * @throws \InvalidArgumentException When it names both.
     */
    public function __construct(
        public ?Area $area = null,
        public ?Tool $tool = null,
    ) {
        if ($area !== null && $tool !== null) {
            throw new \InvalidArgumentException('A violation names one place at most: an area or a tool.');
        }
    }

    /**
     * Whether it names no place.
     */
    public function isNone(): bool
    {
        return $this->area === null && $this->tool === null;
    }

    /**
     * The area its limit is judged by: the area, or the tool's area; null for none.
     */
    public function limitArea(): ?Area
    {
        return $this->area ?? $this->tool?->limitArea();
    }
}
