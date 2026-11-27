<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeItemRequest;
use App\ApiClient\ItemPicture;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/store/{itemId}/pictures/{itemPictureId}/first`: make a picture of an item its first, the one
 * the Store shows (docs/design.md SVC-1), from Make first in the card Pictures. It reads the item for the
 * order its pictures stand in now (`readItem`) and sends that order with this one moved to the front
 * (`changeItem`, `pictureIds`), the others keeping theirs, with the item's version tag the page was drawn
 * with ({@see RecordTags}), so an order changed since is refused and not overwritten. A picture the item does not have is not found.
 * Back to the item's page, which says so, or shows the API's refusal in the card.
 */
final readonly class MakeItemPictureFirst
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The item's page.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request, with the item's tag it was drawn with.
     * @param  string  $itemId  The item.
     * @param  string  $itemPictureId  The picture to put first.
     */
    public function __invoke(Request $request, string $itemId, string $itemPictureId): RedirectResponse
    {
        $back = $this->urls->route('admin.store.show', ['itemId' => $itemId]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeItem', AddItemPicture::FORM, $back);
        }
        $item = $this->api->readItem($itemId);
        if ($item instanceof Refusal) {
            return $this->outcome->refused($request, $item, 'readItem', AddItemPicture::FORM, $back);
        }
        $others = array_values(array_filter(array_map(static fn (ItemPicture $picture): string => $picture->id, $item->pictures), static fn (string $id): bool => $id !== $itemPictureId));
        if (count($others) === count($item->pictures)) {
            return $this->outcome->refusedShown($request, new ShownRefusal(RefusalCode::NotFound->value, 'That picture is not on this item.'), null, $back, []);
        }
        $changed = $this->api->changeItem($itemId, new ChangeItemRequest(pictureIds: [$itemPictureId, ...$others]), $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeItem', AddItemPicture::FORM, $back);
        }

        return $this->outcome->done($request, $back, 'The picture is now first.');
    }
}
