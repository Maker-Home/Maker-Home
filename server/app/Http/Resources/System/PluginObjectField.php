<?php

declare(strict_types=1);

namespace App\Http\Resources\System;

/**
 * A field of a typed object of the plugin interfaces (docs/design.md INT-19).
 */
final readonly class PluginObjectField
{
    /**
     * @param  string  $name  The field's name.
     * @param  string  $type  Its type as PHP writes it, each class by its short name; for a list, the type its doc comment gives.
     * @param  string  $summary  What it holds, from its doc comment.
     * @param  bool  $required  Whether it must be given: it has no default and may not be null.
     */
    public function __construct(
        public string $name,
        public string $type,
        public string $summary,
        public bool $required,
    ) {}
}
