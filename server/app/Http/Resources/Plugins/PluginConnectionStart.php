<?php

declare(strict_types=1);

namespace App\Http\Resources\Plugins;

use App\Enums\Contract\StringFormat;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Contract\NotARecord;

/**
 * Where to send the admin to grant a plugin access at its company (INT-17).
 */
#[Example(['url' => 'https://books.example.org/oauth/authorize?client_id=sample&state=q8Zr2mX7kP5wR8tB'])]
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
