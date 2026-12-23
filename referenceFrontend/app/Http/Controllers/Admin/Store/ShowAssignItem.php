<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\Item;
use App\ApiClient\ItemPrice;
use App\ApiClient\PreviewItemAssignmentRequest;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Payments\AmountShown;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}/recurring-items/new`: the form that gives a person an item (SVC-2): each price
 * of each item on offer, an item with no free unit said so and not offered, and whether the first term is
 * given without charge, with the reason, or charged to the saved card of the person who pays for them.
 *
 * Assign sends the form back to this page, which draws the confirm in its place from a fresh preview, which
 * writes nothing: the days, the price, the tax, the payer's credit that comes off and what the card will be
 * charged, or that it is given without charge. Confirm sends that amount, and is drawn disabled where no unit
 * is free. The confirm carries the key its Assign sent and names the assignment it is for ({@see KEY_FOR}),
 * so pressing again after an unsure answer sends the same key for the same assignment, and a new one for
 * another.
 */
final readonly class ShowAssignItem
{
    /** The page's title. */
    public const string TITLE = 'Assign item';

    /** The form's field that carries back the amount the confirm drew from the preview ({@see AmountShown}). */
    public const string SHOWN = 'shownTotal';

    /**
     * The form's field that names the assignment its key was last sent for, as {@see choice()} writes it, so
     * the key is kept for that same assignment and a new one is made for another.
     */
    public const string KEY_FOR = 'keyFor';

    /** How many items are offered: the largest page the API gives. */
    private const int ITEMS_READ = 200;

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  ApiClient  $api  The API.
     * @param  AdminResponses  $pages  The page for a refusal.
     * @param  RefusalsForPeople  $refusals  The items' refusal, and the preview's, as a person reads it.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  Session  $session  What the last sending of the form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private ApiClient $api,
        private AdminResponses $pages,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     */
    public function __invoke(Request $request, string $personId): Response
    {
        $this->access->token();
        $askedPerson = $this->pool->readPerson($personId);
        $askedItems = $this->pool->listItems(donation: false, limit: self::ITEMS_READ);
        $person = $askedPerson->answer();
        if ($person instanceof Refusal) {
            return $this->pages->refusedPage($person, 'readPerson', self::TITLE);
        }
        $items = $askedItems->answer();
        $offered = $items instanceof Refusal ? [] : array_values(array_filter($items->items, static fn (Item $item): bool => $item->offered));
        $faults = FormFaults::fromSession($this->session);
        $refusal = $faults->refusalFor(AssignItem::FORM);
        $chosen = $request->old('itemPriceId');
        $preview = null;
        // Assign, or a press refused because the price changed, draws the confirm from a fresh preview.
        if ($faults->form === AssignItem::FORM && is_string($chosen) && ($refusal === null || $refusal->code === RefusalCode::PriceChanged->value)) {
            $preview = $this->api->previewItemAssignment(new PreviewItemAssignmentRequest($personId, $chosen, $request->old('withoutCharge') === '1'));
            if ($preview instanceof Refusal) {
                $refusal = $this->refusals->forPerson($preview, 'previewItemAssignment');
                $preview = null;
            }
        }

        // The key is the form's own, kept where the outcome of its last sending is not known, and the confirm
        // carries the key its Assign sent, so every retry of one assignment sends one key.
        $sent = $request->old(IdempotencyKeys::FIELD);
        $kept = $this->keys->forForm($request, AssignItem::FORM);
        $key = $preview !== null && is_string($sent) && preg_match('/^[0-9a-f]{32}$/', $sent) === 1 ? $sent : $kept;
        $keyFor = $request->old(self::KEY_FOR);

        return new Response($this->views->make('admin.store.assign', [
            'person' => $person,
            'items' => $offered,
            'itemsRefusal' => $items instanceof Refusal ? $this->refusals->forPerson($items, 'listItems') : null,
            'idempotencyKey' => $key,
            'keyFor' => $preview !== null ? self::choice((string) $chosen, $request->old('withoutCharge') === '1') : ($key === $sent && is_string($keyFor) ? $keyFor : ''),
            'refusal' => $refusal,
            'preview' => $preview,
            'shown' => $preview === null ? null : AmountShown::field($preview->amountDue),
            'chosenPrice' => $preview === null ? null : self::priceOf($offered, (string) $chosen),
        ])->render());
    }

    /**
     * The assignment a key is sent for, as the form names it: the price and whether it is without charge.
     * The person is the page's own.
     *
     * @param  bool  $withoutCharge  Whether it is given without charge.
     */
    public static function choice(string $itemPriceId, bool $withoutCharge): string
    {
        return $itemPriceId.($withoutCharge ? ' free' : ' charged');
    }

    /**
     * The item whose price was chosen, with that price, for the confirm's heading.
     *
     * @param  list<Item>  $items  The items on offer.
     * @return ?array{0: Item, 1: ItemPrice} Null where no item on offer has that price.
     */
    private static function priceOf(array $items, string $itemPriceId): ?array
    {
        foreach ($items as $item) {
            foreach ($item->prices as $price) {
                if ($price->id === $itemPriceId) {
                    return [$item, $price];
                }
            }
        }

        return null;
    }
}
