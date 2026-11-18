<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Items;

use App\Models\Items\Item;
use App\Models\Items\ItemPicture;
use App\Services\Items\ItemPictures;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;

/**
 * Read a picture of an item, as the file (docs/design.md SVC-1, POR-20, SEC-17, SEC-62): a picture is
 * public, so it is given to anyone who names the item and the picture, whether the item is offered or not.
 * A picture that is not that item's is answered not found, as one that is not there. Its bytes never change
 * under its id.
 */
final readonly class ReadItemPicture
{
    /**
     * @param  ItemPictures  $pictures  Gives the picture.
     */
    public function __construct(private ItemPictures $pictures) {}

    /**
     * The picture.
     *
     * @param  Item  $itemId  The item the path names, which the picture's path is resolved under.
     * @param  ItemPicture  $itemPictureId  The picture of it the path names.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` where the picture's file is gone;
     *                                    `unavailable` when it cannot be given now.
     */
    public function __invoke(Item $itemId, ItemPicture $itemPictureId): StoredFileDownload|Refusal
    {
        return $this->pictures->download($itemPictureId);
    }
}
