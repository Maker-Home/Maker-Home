<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Items;

use App\Models\Items\Item;
use App\Models\Items\ItemPicture;
use App\Services\Items\ItemPictures;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Remove a picture of an item (SVC-1, POR-20): its file, then its record; the pictures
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
     * @return Refusal|null A refusal with code `notFound` for a picture removed meanwhile.
     */
    public function __invoke(Item $itemId, ItemPicture $itemPictureId): ?Refusal
    {
        return $this->pictures->remove($itemId, $itemPictureId) ? null : StandardRefusals::notFound();
    }
}
