<?php

declare(strict_types=1);

namespace App\Http\Resources\Directory;

/**
 * One page of the fields in use, by their keys (docs/design.md MEM-13, API-5).
 */
final readonly class ProfileFieldList
{
    /**
     * @param  list<ProfileField>  $items  The fields, by their keys.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
