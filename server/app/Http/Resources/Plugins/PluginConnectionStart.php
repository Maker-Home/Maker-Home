<?php

declare(strict_types=1);

namespace App\Http\Resources\Plugins;

use App\Enums\Contract\StringFormat;
use App\Support\Contract\Format;
use App\Support\Contract\NotARecord;

/**
 * Where to send the admin to grant a plugin access at its company (docs/design.md INT-17).
 */
#[NotARecord('address', 'The address is the company\'s page where access is granted.')]
final readonly class PluginConnectionStart
{
    /**
     * @param  string  $address  The company's address to send the admin to. It carries a state of one use, good for ten minutes.
     */
    public function __construct(
        #[Format(StringFormat::Uri)] public string $address,
    ) {}
}
