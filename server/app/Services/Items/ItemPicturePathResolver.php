<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\PathRecordResolver;
use App\Models\Items\Item;
use App\Models\Items\ItemPicture;

/**
 * Resolves `itemPictureId` in a path (docs/design.md SEC-10): a picture of the item that comes before it
 * in the path, by its public id, so one item's path never reaches another's picture. Whether the caller
 * may reach it is the permission function's, asked next.
 */
final readonly class ItemPicturePathResolver implements PathRecordResolver
{
    /**
     * @param  ItemPictures  $pictures  The pictures.
     */
    public function __construct(private ItemPictures $pictures) {}

    /**
     * The picture an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The item, which comes before it in the path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?ItemPicture
    {
        $item = $resolvedBefore['itemId'] ?? null;

        return $item instanceof Item ? $this->pictures->find($item, $value) : null;
    }

    /**
     * The record it is a part of: it narrows to the `itemId` before it, and answers another's as none.
     */
    #[\Override]
    public function parentParameter(): string
    {
        return 'itemId';
    }
}
