<?php

declare(strict_types=1);

namespace App\Http\Resources\System;

use App\Support\Contract\Example;

/**
 * An optional ability of a plugin interface (INT-4, INT-19): what a plugin that declares it can
 * do, and the PHP interface it then implements where the ability adds calls.
 */
#[Example(['key' => 'savesMethods', 'summary' => 'Saves a payer\'s method to be charged later.', 'interface' => null])]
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
