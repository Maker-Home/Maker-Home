<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\ApiPool;
use App\ApiClient\Item;
use App\ApiClient\ItemList;
use App\ApiClient\PendingCall;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\Lists\RecordChoices;
use Illuminate\Container\Attributes\Scoped;

/**
 * The Store items that hand out numbered units, as the units board's Item pill offers them and as the board
 * draws a card for each (docs/design.md SVC-14, ADM-1, listItems): the API's, asked once in a request, up to
 * the largest page it gives, for a person who may list items.
 */
#[Scoped]
final class ItemChoices implements RecordChoices
{
    /** The most items read: the largest page the API gives. */
    public const int ITEMS = 200;

    /** Whether the read has been asked in this request. */
    private bool $askedOnce = false;

    /** @var ?PendingCall<ItemList> The read asked; null until it is, or where the person may not make it. */
    private ?PendingCall $asked = null;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $access  What the person may do.
     */
    public function __construct(
        private readonly ApiPool $pool,
        private readonly CurrentPerson $access,
    ) {}

    /**
     * Ask for the read the choices are made of, in the request's pool, once, where the person may make it.
     */
    #[\Override]
    public function ask(): void
    {
        if ($this->askedOnce) {
            return;
        }
        $this->askedOnce = true;
        if ($this->access->mayCall('listItems')) {
            $this->asked = $this->pool->listItems(limit: self::ITEMS);
        }
    }

    /**
     * The items with numbered units, in the list's order; null where the person may not list items or the
     * API refused.
     *
     * @return ?list<Item>
     */
    public function numbered(): ?array
    {
        $this->ask();
        $items = $this->asked?->answer();
        if (! $items instanceof ItemList) {
            return null;
        }

        return array_values(array_filter($items->items, static fn (Item $item): bool => $item->numbered));
    }

    /**
     * Each item with numbered units, its name by its id.
     *
     * @return ?array<string, string> Null where the person may not list items, or the API refused.
     */
    #[\Override]
    public function choices(): ?array
    {
        $items = $this->numbered();
        if ($items === null) {
            return null;
        }
        $choices = [];
        foreach ($items as $item) {
            $choices[$item->id] = $item->name;
        }

        return $choices;
    }
}
