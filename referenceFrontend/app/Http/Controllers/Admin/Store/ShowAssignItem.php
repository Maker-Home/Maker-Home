<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\ApiClient;
use App\ApiClient\Item;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}/recurringItems/new`: the form that gives a person an item (docs/design.md
 * SVC-2, assignItem): the person (readPerson), and each price of each item on offer to choose from
 * (listItems), an item with no free unit said so and not offered; then whether its first term is
 * given without charge, with the reason, or charged to the saved card of the person who pays for them.
 * Two calls. It is opened from the person's page. The form carries an idempotency key
 * ({@see IdempotencyKeys}), the one it last sent where that sending's outcome is not known, so a press
 * after an unsure answer gives no second recurring item.
 */
final readonly class ShowAssignItem
{
    /** The page's title. */
    public const string TITLE = 'Assign item';

    /** How many items are offered: the largest page the API gives. */
    private const int ITEMS_READ = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  RefusalsForPeople  $refusals  The items' refusal as a person reads it.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $pages,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): Response
    {
        $person = $this->api->readPerson($personId);
        if ($person instanceof Refusal) {
            return $this->pages->refusedPage($person, 'readPerson', self::TITLE);
        }
        $items = $this->api->listItems(donation: false, limit: self::ITEMS_READ);

        return new Response($this->views->make('admin.store.assign', [
            'person' => $person,
            'items' => $items instanceof Refusal ? [] : array_values(array_filter($items->items, static fn (Item $item): bool => $item->offered)),
            'itemsRefusal' => $items instanceof Refusal ? $this->refusals->forPerson($items, 'listItems') : null,
            'idempotencyKey' => $this->keys->forForm($request, AssignItem::FORM),
        ])->render());
    }
}
