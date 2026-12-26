<?php

declare(strict_types=1);

namespace App\Http\Resources\Items;

use App\Models\Items\Item as ItemRecord;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * Enough of an item to name it (SVC-1): its id, its name and whether it is a donation.
 */
#[Example(['id' => 'Bs5kD8tL', 'name' => 'Wood shop locker', 'donation' => false])]
final readonly class ItemSummary
{
    /**
     * @param  PublicId  $id  The item's id.
     * @param  string  $name  What it is called.
     * @param  bool  $donation  Whether it is a donation.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public bool $donation,
    ) {}

    /**
     * The answer for an item.
     *
     * @param  ItemRecord  $item  The item.
     */
    public static function of(ItemRecord $item): self
    {
        return new self($item->publicId(), $item->name, $item->donation);
    }
}
