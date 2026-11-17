<?php

declare(strict_types=1);

namespace App\Http\Resources\Items;

use App\Models\Items\Item as ItemRecord;
use App\Support\PublicId;

/**
 * Enough of an extra item to name it (docs/design.md SVC-1): its id and its name.
 */
final readonly class ItemSummary
{
    /**
     * @param  PublicId  $id  The item's id.
     * @param  string  $name  What it is called.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
    ) {}

    /**
     * The answer for an item.
     *
     * @param  ItemRecord  $item  The item.
     */
    public static function of(ItemRecord $item): self
    {
        return new self($item->publicId(), $item->name);
    }
}
