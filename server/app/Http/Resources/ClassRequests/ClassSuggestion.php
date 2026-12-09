<?php

declare(strict_types=1);

namespace App\Http\Resources\ClassRequests;

use App\Http\Resources\Reference;
use App\Support\Contract\References;

/**
 * A class a person suggested that does not exist yet (docs/design.md EVT-17), as they typed it, with the area
 * it belongs to.
 */
final readonly class ClassSuggestion
{
    /**
     * @param  string  $name  The name of the class.
     * @param  string  $description  What it would teach.
     * @param  ?Reference  $area  The area it belongs to, whose stewards are told of it and answer it; null for none.
     */
    public function __construct(
        public string $name,
        public string $description,
        #[References('area')] public ?Reference $area,
    ) {}
}
