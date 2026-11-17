<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Items;

use App\Models\Items\Item;
use App\Models\Items\ItemPicture;
use App\Services\Items\ItemAnswers;
use App\Services\Items\ItemPictures;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read a picture of an item, as the file (docs/design.md SVC-1, POR-20, SEC-17, SEC-62): given to whoever
 * may read the item, so anyone sees the pictures of an item that is offered now, and a caller who may
 * manage items those of any item. Anyone else is answered not found, exactly as an item that is not there.
 * Its bytes never change under its id.
 */
final readonly class ReadItemPicture
{
    /**
     * @param  ItemAnswers  $answers  Whether the caller reads every item.
     * @param  ItemPictures  $pictures  Gives the picture.
     */
    public function __construct(
        private ItemAnswers $answers,
        private ItemPictures $pictures,
    ) {}

    /**
     * The picture.
     *
     * @param  Request  $request  The call, for who is calling.
     * @param  Item  $itemId  The item the path names.
     * @param  ItemPicture  $itemPictureId  The picture of it the path names.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` for a picture of an item not
     *                                    offered, to a caller who may not manage items; `unavailable` when
     *                                    it cannot be given now.
     */
    public function __invoke(Request $request, Item $itemId, ItemPicture $itemPictureId): StoredFileDownload|Refusal
    {
        if (! $itemId->offered && ! $this->answers->wholeFor(Caller::of($request))) {
            return StandardRefusals::notFound();
        }

        return $this->pictures->download($itemPictureId);
    }
}
