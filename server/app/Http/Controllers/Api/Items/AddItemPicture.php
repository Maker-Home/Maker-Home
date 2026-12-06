<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Items;

use App\Http\Requests\Items\AddItemPictureRequest;
use App\Http\Resources\Items\ItemPicture;
use App\Models\Items\Item;
use App\Services\Items\ItemPictures;
use App\Support\Files\FileRefused;
use App\Support\Files\PictureAddresses;
use App\Support\Refusal;

/**
 * Add a picture to an item, after the ones it has (docs/design.md SVC-1, POR-20, SEC-17): an item has at
 * most six. Its type is read from its bytes, whatever it is said to be, and its width and height from its
 * own header. It is shown to everyone who may read the item.
 */
final readonly class AddItemPicture
{
    /**
     * @param  ItemPictures  $pictures  Keeps the picture.
     * @param  PictureAddresses  $addresses  The URL of the picture's read.
     */
    public function __construct(private ItemPictures $pictures, private PictureAddresses $addresses) {}

    /**
     * Add it.
     *
     * @param  AddItemPictureRequest  $request  The picture.
     * @param  Item  $itemId  The item the path names.
     * @return ItemPicture|Refusal A refusal with code `fileRefused` for a picture of a type not taken, too
     *                             large, too wide or tall, or empty; `itemPictureLimitReached` where the item has six
     *                             pictures; `requestTooLarge` for a body past what one request may carry;
     *                             `unavailable` when no file can be kept now, or when fewer bytes arrived
     *                             than the call stated.
     */
    public function __invoke(AddItemPictureRequest $request, Item $itemId): ItemPicture|Refusal
    {
        $sent = $request->sentFile($this->pictures->largestBytes());
        if ($sent instanceof Refusal) {
            return $sent;
        }
        $kept = $this->pictures->add($itemId, $sent);
        if ($kept instanceof FileRefused) {
            return $kept->refusal();
        }

        return $kept instanceof Refusal ? $kept : ItemPicture::of($kept[0], $this->addresses->ofItemPicture($itemId->publicId(), $kept[0]->publicId()));
    }
}
