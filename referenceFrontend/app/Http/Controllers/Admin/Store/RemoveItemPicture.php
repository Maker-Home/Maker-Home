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
 * `DELETE /admin/store/{itemId}/pictures/{itemPictureId}`: remove a picture of an item; the pictures after it
 * move up (SVC-1).
 */
final readonly class RemoveItemPicture
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /** Send it. */
    public function __invoke(Request $request, string $itemId, string $itemPictureId): RedirectResponse
    {
        $back = $this->urls->route('admin.store.show', ['itemId' => $itemId]);
        $removed = $this->api->removeItemPicture($itemId, $itemPictureId);
        if ($removed instanceof Refusal) {
            return $this->outcome->refused($request, $removed, 'removeItemPicture', AddItemPicture::FORM, $back);
        }

        return $this->outcome->shown($request, $back, ShowItem::PICTURES);
    }
}
