<?php

declare(strict_types=1);

namespace App\Http\Resources\Plugins;

/**
 * One page of the installed plugins (docs/design.md INT-2, API-5).
 */
final readonly class PluginList
{
    /**
     * @param  list<Plugin>  $items  The plugins, in name order.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
