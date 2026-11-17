<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Items;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Item;
use App\ApiClient\ItemTakenBy;
use App\ApiClient\RecurringItem;
use App\ApiClient\RecurringItemState;
use App\ApiClient\Refusal;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalAnswers;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormFaults;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /portal/services`: the member's Items page (docs/design.md POR-6, SVC-2, SVC-4, SVC-8, W-20):
 * what they hold now, from `listPersonRecurringItems`, each with its unit and where it is, how often it is
 * charged, its last paid day and when it is next charged or ends, with End it for one that still runs; and
 * the items members take themselves, from `listItems`, each with its prices and, for one with
 * numbered units, how many are free, and a Take link for each price, or the server's words where no unit is
 * free. Two calls. A list the API refuses says so where it would stand, and the rest is drawn.
 */
final readonly class ShowItems
{
    /** The page's title. */
    public const string TITLE = 'Store';

    /** The name of the forms that end a holding, for a refusal shown at the top. */
    public const string FORM = 'items';

    /** How many of the person's holdings, and of the items, are read: one page, more than are kept. */
    public const int LIST_LIMIT = 50;

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose items these are.
     * @param  PortalAnswers  $answers  The page when the API refuses who is calling.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  Session  $session  What the last form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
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
        $holdings = $this->api->listPersonRecurringItems($token->personId, null, self::LIST_LIMIT);
        $items = $this->api->listItems(donation: false, limit: self::LIST_LIMIT);

        return new Response($this->views->make('portal.items.show', [
            'holdings' => $holdings instanceof Refusal ? [] : array_values(array_filter($holdings->items, self::shown(...))),
            'holdingsRefused' => $holdings instanceof Refusal ? $this->refusals->forPerson($holdings, 'listPersonRecurringItems') : null,
            'items' => $items instanceof Refusal ? [] : array_values(array_filter($items->items, self::takenByMembers(...))),
            'itemsRefused' => $items instanceof Refusal ? $this->refusals->forPerson($items, 'listItems') : null,
            'faults' => FormFaults::fromSession($this->session),
        ])->render());
    }

    /**
     * Whether a holding is shown: one that runs or waits for its unit to be emptied, and not one ended
     * whose unit was emptied or that had none.
     *
     * @param  RecurringItem  $holding  The holding.
     */
    private static function shown(RecurringItem $holding): bool
    {
        return $holding->state !== RecurringItemState::Ended || ($holding->unit !== null && $holding->unitReleasedAt === null);
    }

    /**
     * Whether a member takes the item themselves now: one offered that members in good standing take.
     *
     * @param  Item  $item  The item.
     */
    private static function takenByMembers(Item $item): bool
    {
        return $item->offered && $item->takenBy === ItemTakenBy::MembersInGoodStanding;
    }
}
