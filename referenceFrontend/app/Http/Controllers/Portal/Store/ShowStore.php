<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Store;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Item;
use App\ApiClient\Refusal;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalAnswers;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\PortalRecurring;
use App\Support\Admin\FormFaults;
use App\Support\Portal\PortalRefusals;
use App\Support\Portal\StoreWords;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /portal/store`: the member's Store, laid out as a shop (docs/design.md POR-20, PAY-18, SVC-1, SVC-2,
 * SVC-4, W-20): under the headings Items and Donations, a grid of tiles (`<x-item-tile>`), one for each
 * item offered that a member buys themselves or that anyone may, from one `listItems`: its first picture,
 * its name, one line of price and, for a numbered item, how many units are free or that it is sold out,
 * each a link to the item's page ({@see ShowStoreItem}), where it is bought or given. A heading with
 * nothing under it is not drawn. Under the grids, the card Recurring, everything of theirs that recurs
 * ({@see PortalRecurring}), each with End, or Stop for a donation. Two calls beside the shell's; the
 * pictures are fetched by the browser. A list the API refuses says so where the grids would stand, and
 * the rest is drawn. End and Stop act in place (public/assets/parts.js) and redraw the card
 * ({@see self::RECURRING}).
 */
final readonly class ShowStore
{
    /** The page's title. */
    public const string TITLE = 'Store';

    /** The parts End and Stop redraw: the card Recurring, with its refusal. */
    public const string RECURRING = RecurringPage::PART;

    /** The name of the page's forms, for a refusal shown at the top. */
    public const string FORM = 'store';

    /** How many tiles stand in the first row at the widest: those after it fetch their picture lazily. */
    public const int FIRST_ROW = 4;

    /** How many items are read: one page, more than are offered. */
    public const int LIST_LIMIT = 50;

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose Store it is.
     * @param  PortalRecurring  $recurring  What of the person's recurs, which the card Recurring draws.
     * @param  PortalAnswers  $answers  The page when the API refuses who is calling.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  Session  $session  What the last form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private PortalRecurring $recurring,
        private PortalAnswers $answers,
        private RefusalsForPeople $refusals,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->answers->refusedPage($token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::TITLE);
        }
        $this->recurring->items();
        $items = $this->api->listItems(limit: self::LIST_LIMIT);
        $offered = $items instanceof Refusal ? [] : array_values(array_filter($items->items, StoreWords::offered(...)));

        return new Response($this->views->make('portal.store.show', [
            'items' => array_values(array_filter($offered, static fn (Item $item): bool => ! $item->donation)),
            'donations' => array_values(array_filter($offered, static fn (Item $item): bool => $item->donation)),
            'itemsRefused' => $items instanceof Refusal ? $this->refusals->forPerson($items, 'listItems') : null,
            'faults' => FormFaults::fromSession($this->session),
        ])->render());
    }
}
