<?php

declare(strict_types=1);

namespace App\Http\Resources\Shops;

use App\Models\Shops\Shop as ShopRecord;
use App\Support\PublicId;

/**
 * A shop, as the API gives it (docs/design.md ACC-29, D109, D126): a named group of tools and areas that
 * a shop steward is responsible for. One shape for its row of the list and every write to it.
 */
final readonly class Shop
{
    /**
     * @param  PublicId  $id  The shop's id.
     * @param  string  $name  What the organization calls it, 1 to 100 characters.
     * @param  ?\DateTimeInterface  $retiredAt  When it was retired; null while it is not. A retired shop takes no change.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  \DateTimeInterface  $updatedAt  When it last changed.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public ?\DateTimeInterface $retiredAt,
        public \DateTimeInterface $createdAt,
        public \DateTimeInterface $updatedAt,
    ) {}

    /**
     * The answer for a shop.
     *
     * @param  ShopRecord  $shop  The shop, saved.
     */
    public static function of(ShopRecord $shop): self
    {
        return new self($shop->publicId(), $shop->name, $shop->retired_at, $shop->created_at, $shop->updated_at);
    }
}
