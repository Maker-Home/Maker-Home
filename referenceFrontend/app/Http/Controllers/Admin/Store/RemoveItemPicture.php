<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/store/{itemId}/pictures/{itemPictureId}`: remove a picture of an item (docs/design.md
 * SVC-1, `removeItemPicture`), from its "are you sure" in the card Pictures; the pictures after it move up.
 * Back to the item's page, which says so, or shows the API's refusal in the card.
 */
final readonly class RemoveItemPicture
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
     * @param  Request  $request  The form's request.
     * @param  string  $itemId  The item.
     * @param  string  $itemPictureId  The picture.
     */
    public function __invoke(Request $request, string $itemId, string $itemPictureId): RedirectResponse
    {
        $back = $this->urls->route('admin.store.show', ['itemId' => $itemId]);
        $removed = $this->api->removeItemPicture($itemId, $itemPictureId);
        if ($removed instanceof Refusal) {
            return $this->outcome->refused($request, $removed, 'removeItemPicture', AddItemPicture::FORM, $back);
        }

        return $this->outcome->done($request, $back, 'The picture was removed.');
    }
}
