<?php

declare(strict_types=1);

namespace App\Http\Resources\System;

/**
 * An optional ability of a plugin interface (docs/design.md INT-4, INT-19): what a plugin that declares it can
 * do, and the PHP interface it then implements where the ability adds calls.
 */
final readonly class PluginInterfaceAbility
{
    /**
     * @param  string  $key  The ability's key, as a manifest declares it.
     * @param  string  $summary  What a plugin that declares it can do, from its doc comment.
     * @param  ?string  $interface  The fully qualified PHP interface a plugin that declares it implements; null where it adds no call.
     */
    public function __construct(
        public string $key,
        public string $summary,
        public ?string $interface,
    ) {}
}
