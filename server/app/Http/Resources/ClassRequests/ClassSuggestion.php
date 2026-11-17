<?php

declare(strict_types=1);

namespace App\Http\Resources\ClassRequests;

/**
 * A class a person suggested that does not exist yet (docs/design.md EVT-17), as they typed it.
 */
final readonly class ClassSuggestion
{
    /**
     * @param  string  $name  The name of the class.
     * @param  string  $description  What it would teach.
     */
    public function __construct(
        public string $name,
        public string $description,
    ) {}
}
