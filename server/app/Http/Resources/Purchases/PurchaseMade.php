<?php

declare(strict_types=1);

namespace App\Http\Resources\Purchases;

use App\Enums\Purchases\PurchaseMadeType;
use App\Support\Contract\Example;
use App\Support\Purchases\PurchaseMadeItem;

/** One thing completing a purchase made, as the API gives it (PAY-2). */
#[Example(['type' => 'invoice', 'id' => 'Zr2gY6nB'])]
final readonly class PurchaseMade
{
    /**
     * @param  PurchaseMadeType  $type  What it is.
     * @param  string  $id  Its id.
     */
    public function __construct(
        public PurchaseMadeType $type,
        public string $id,
    ) {}

    /**
     * The answer for a thing made.
     *
     * @param  PurchaseMadeItem  $item  The thing.
     */
    public static function of(PurchaseMadeItem $item): self
    {
        return new self($item->type, $item->id);
    }
}
