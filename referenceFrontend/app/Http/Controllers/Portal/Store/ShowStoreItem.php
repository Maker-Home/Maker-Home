<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Store;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Portal\PortalAnswers;
use App\Support\Admin\FormFaults;
use App\Support\Admin\FormInput;
use App\Support\Portal\StoreWords;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /portal/store/{itemId}`: one item of the member's Store, on a page of its own (docs/design.md POR-20,
 * PAY-18, SVC-1, SVC-4), from one `readItem`: its pictures, the one chosen large and the others small
 * under it, each a link that chooses it (`?picture=2`, counted from one, with no script); its name, its
 * description and, for a numbered item, how many units are free. Then a button for each price with an
 * amount set, in the API's order, each leading to the page that buys it ({@see ShowBuyItem}); and for a
 * donation whose giver chooses, the amount, how often, and Give ({@see ShowGiveAmount}). A numbered item
 * with no unit free says it is sold out and offers no button. An item the Store does not offer, or one the
 * API refuses, is answered as the Store answers it: not found, or the refusal in the API's words.
 */
final readonly class ShowStoreItem
{
    /** The query field that chooses the picture shown large, counted from one. */
    public const string PICTURE = 'picture';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalAnswers  $answers  The page when the API refuses.
     * @param  Session  $session  What the last form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PortalAnswers $answers,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the picture chosen.
     * @param  string  $itemId  The item.
     *
     * @throws NotFoundHttpException Where the Store does not offer the item.
     */
    public function __invoke(Request $request, string $itemId): Response
    {
        $item = $this->api->readItem($itemId);
        if ($item instanceof Refusal) {
            return $this->answers->refusedPage($item, 'readItem', ShowStore::TITLE);
        }
        if (! StoreWords::offered($item)) {
            throw new NotFoundHttpException;
        }
        $asked = FormInput::query($request, self::PICTURE);
        $chosen = $asked !== null && preg_match('/^[1-9]\d{0,2}$/', $asked) === 1 && (int) $asked <= count($item->pictures) ? (int) $asked - 1 : 0;

        return new Response($this->views->make('portal.store.item', [
            'item' => $item,
            'chosen' => $chosen,
            'faults' => FormFaults::fromSession($this->session),
        ])->render());
    }
}
