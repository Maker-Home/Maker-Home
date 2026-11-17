<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Items;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\ItemPrice;
use App\ApiClient\PreviewItemTakeRequest;
use App\ApiClient\Refusal;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalAnswers;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /portal/services/{itemId}/terms/{itemPriceId}`: taking an item, with the price shown before
 * the press (docs/design.md POR-6, SVC-2, SVC-3, W-20): the item and its term (`readItem`), what
 * taking it now would charge, for which days and how many units are free (`previewItemTake`, which
 * writes nothing), and the member's saved card (`listPersonPaymentMethods`). Three calls. With a saved
 * card, one press takes it and charges that card; with none, a press saves a card at the checkout page,
 * which comes back here; one priced at nothing needs no card. Where no unit is free, or the API refuses
 * the take, the page says so in the server's words and offers no press. The form carries an idempotency
 * key ({@see IdempotencyKeys}), so a second press takes it once.
 */
final readonly class ShowTakeItem
{
    /** The page's title. */
    public const string TITLE = 'Take a service';

    /** The name of the page's forms, for a refusal shown at the top. */
    public const string FORM = 'takeItem';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Who is taking it.
     * @param  PortalAnswers  $answers  The page when the API refuses the item or who is calling.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  IdempotencyKeys  $keys  The key the form sends once.
     * @param  Session  $session  What the last form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private PortalAnswers $answers,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $itemId  The item's id, from the path.
     * @param  string  $itemPriceId  The term's id, from the path.
     *
     * @throws NotFoundHttpException For a term the item is not offered on now.
     */
    public function __invoke(Request $request, string $itemId, string $itemPriceId): Response
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->answers->refusedPage($token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::TITLE);
        }
        $item = $this->api->readItem($itemId);
        if ($item instanceof Refusal) {
            return $this->answers->refusedPage($item, 'readItem', self::TITLE);
        }
        $term = null;
        foreach ($item->terms as $offered) {
            if ($offered->id === $itemPriceId && $offered->offered) {
                $term = $offered;
            }
        }
        if (! $term instanceof ItemPrice) {
            throw new NotFoundHttpException;
        }
        $preview = $this->api->previewItemTake($token->personId, new PreviewItemTakeRequest($itemPriceId));
        $methods = $this->api->listPersonPaymentMethods($token->personId);

        return new Response($this->views->make('portal.items.take', [
            'item' => $item,
            'term' => $term,
            'preview' => $preview instanceof Refusal ? null : $preview,
            'previewRefused' => $preview instanceof Refusal ? $this->refusals->forPerson($preview, 'previewItemTake') : null,
            'method' => $methods instanceof Refusal ? null : ($methods->items[0] ?? null),
            'methodsRefused' => $methods instanceof Refusal ? $this->refusals->forPerson($methods, 'listPersonPaymentMethods') : null,
            'faults' => FormFaults::fromSession($this->session),
            'takeKey' => $this->keys->forForm($request, self::FORM),
        ])->render());
    }
}
