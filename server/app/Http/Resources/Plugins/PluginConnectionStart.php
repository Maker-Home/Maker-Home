<?php

declare(strict_types=1);

namespace App\Http\Resources\Plugins;

use App\Enums\Contract\StringFormat;
use App\Support\Contract\Format;
use App\Support\Contract\NotARecord;

/**
 * Where to send the admin to grant a plugin access at its company (docs/design.md INT-17).
 */
#[NotARecord('url', 'The URL is the company\'s page where access is granted.')]
final readonly class PluginConnectionStart
{
    /**
     * @param  string  $url  The company's URL to send the admin to. It carries a state of one use, good for ten minutes.
     */
    public function __construct(
        #[Format(StringFormat::Uri)] public string $url,
    ) {}
}
