<?php

declare(strict_types=1);

namespace App\Http\Resources\System;

/**
 * A field of a plugin's `manifest.json` (docs/design.md INT-2, INT-19), as the server reads it.
 */
final readonly class PluginManifestField
{
    /**
     * @param  string  $name  The field's name in the manifest.
     * @param  string  $summary  What it holds.
     * @param  bool  $required  Whether every manifest gives it.
     */
    public function __construct(
        public string $name,
        public string $summary,
        public bool $required,
    ) {}
}
