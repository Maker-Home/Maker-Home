<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/store/{itemId}/pictures/new`: the form that adds a picture to an item (docs/design.md SVC-1,
 * addItemPicture), which Add picture in the head of the item's card Pictures opens in a modal, and which
 * is a page of its own with script off. It reads nothing: the field, its limits and the idempotency key
 * its press sends once ({@see AddItemPicture::FORM}) are all it draws, and the API refuses a seventh
 * picture, or a file that is no picture it takes, in its own words.
 */
final readonly class ShowAddItemPicture
{
    /** The form's title. */
    public const string TITLE = 'Add a picture';

    /**
     * @param  IdempotencyKeys  $keys  The key the form sends, kept across a refusal.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private IdempotencyKeys $keys,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $itemId  The item's id, from the path.
     */
    public function __invoke(Request $request, string $itemId): Response
    {
        return new Response($this->views->make('admin.store.addPicture', [
            'itemId' => $itemId,
            'pictureKey' => $this->keys->forForm($request, AddItemPicture::FORM),
        ])->render());
    }
}
