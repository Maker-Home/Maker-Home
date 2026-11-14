<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\Support\Api\ShownRefusal;

/**
 * One card of the admin home that shows the first few of a list (docs/design.md QUE-1, OPS-4): the
 * items as the API answered them, whether the list holds more than the card shows, or the API's refusal
 * in its words. It carries no figure: no list answers how many it holds, and the card never counts one
 * by paging it.
 *
 * @template-covariant T of object
 */
final readonly class DashboardList
{
    /**
     * @param  list<T>  $items  The items the card shows, in the API's order; empty where there are none or the API refused.
     * @param  bool  $more  Whether the list holds more than the card shows.
     * @param  ?ShownRefusal  $refusal  The API's refusal, in its words; null where it answered.
     */
    private function __construct(
        public array $items,
        public bool $more,
        public ?ShownRefusal $refusal,
    ) {}

    /**
     * The items the API answered.
     *
     * @template U of object
     *
     * @param  list<U>  $items  The items the card shows.
     * @param  bool  $more  Whether the list holds more than these.
     * @return self<U>
     */
    public static function of(array $items, bool $more): self
    {
        return new self($items, $more, null);
    }

    /**
     * The API refused the list.
     *
     * @param  ShownRefusal  $refusal  The refusal, in its words.
     * @return self<never>
     */
    public static function refused(ShownRefusal $refusal): self
    {
        return new self([], false, $refusal);
    }

    /**
     * Whether the card has nothing to show and no refusal: it then says so in a sentence of its own.
     */
    public function isEmpty(): bool
    {
        return $this->items === [] && $this->refusal === null;
    }
}
