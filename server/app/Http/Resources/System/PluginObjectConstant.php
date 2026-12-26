<?php

declare(strict_types=1);

namespace App\Http\Resources\System;

use App\Support\Contract\Example;

/**
 * A public constant of a typed object of the plugin interfaces, such as a longest length, or a case of an
 * enum (INT-19).
 */
#[Example(['name' => 'MOST_LINES', 'value' => '50', 'summary' => 'The most lines a charge carries.'])]
final readonly class PluginObjectConstant
{
    /**
     * @param  string  $name  The constant's or the case's name.
     * @param  string  $value  Its value as text: a list as JSON, an enum case's value as it is.
     * @param  string  $summary  What it is, from its doc comment; empty where it has none.
     */
    public function __construct(
        public string $name,
        public string $value,
        public string $summary,
    ) {}
}
