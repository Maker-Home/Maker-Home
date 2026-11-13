<?php

declare(strict_types=1);

namespace App\Http\Resources\Settings;

/**
 * One page of the system settings, in name order (docs/design.md OPS-16, API-5).
 */
final readonly class SettingList
{
    /**
     * @param  list<Setting>  $items  The settings.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
