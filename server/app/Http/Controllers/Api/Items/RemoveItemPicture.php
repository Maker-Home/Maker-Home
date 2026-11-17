<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Items;

use App\Models\Items\Item;
use App\Models\Items\ItemPicture;
use App\Services\Items\ItemPictures;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Remove a picture of an item (docs/design.md SVC-1, POR-20): its file, then its record; the pictures
 * after it move up. A picture that is not the item's is not found.
 */
final readonly class RemoveItemPicture
{
    /**
     * @param  ItemPictures  $pictures  Removes the picture.
     */
    public function __construct(private ItemPictures $pictures) {}

    /**
     * Remove it.
     *
     * @param  Item  $itemId  The item the path names.
     * @param  ItemPicture  $itemPictureId  The picture of it the path names.
     * @return Refusal|null A refusal with code `notFound` where it was removed meanwhile.
     */
    public function __invoke(Item $itemId, ItemPicture $itemPictureId): ?Refusal
    {
        return $this->pictures->remove($itemId, $itemPictureId) ? null : StandardRefusals::notFound();
    }
}
