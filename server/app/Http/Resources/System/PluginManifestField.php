<?php

declare(strict_types=1);

namespace App\Http\Resources\System;

use App\Support\Contract\Example;

/**
 * A field of a plugin's `manifest.json` (INT-2, INT-19), as the server reads it.
 */
#[Example(['name' => 'capability', 'summary' => 'The capability the plugin implements.', 'required' => true])]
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
