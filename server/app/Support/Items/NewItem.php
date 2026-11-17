<?php

declare(strict_types=1);

namespace App\Support\Items;

use App\Enums\Items\ItemTakenBy;

/**
 * The facts of an extra item to be made (docs/design.md SVC-1, SVC-3). It is made in the class of its
 * type of line; the tax table sets it apart in another (PAY-67).
 */
final readonly class NewItem
{
    /**
     * @param  string  $name  What it is called.
     * @param  list<ItemPriceInput>  $terms  The terms it is offered on, at most one of each length.
     * @param  bool  $numbered  Whether it hands out numbered units, so that it is limited to them.
     * @param  ItemTakenBy  $takenBy  Who may take it.
     * @param  int  $gracePeriodSeconds  How long past the last paid day a holding of it is in grace.
     * @param  bool  $offered  Whether it may be taken once it is made.
     */
    public function __construct(
        public string $name,
        public array $terms,
        public bool $numbered,
        public ItemTakenBy $takenBy,
        public int $gracePeriodSeconds,
        public bool $offered,
    ) {}
}
