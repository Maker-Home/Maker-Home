<?php

declare(strict_types=1);

namespace App\Http\Resources\Shops;

use App\Models\Shops\Shop;
use App\Support\PublicId;

/**
 * A shop named in another record's answer (docs/design.md ACC-29): its id and its name together.
 */
final readonly class ShopSummary
{
    /**
     * @param  PublicId  $id  The shop's id.
     * @param  string  $name  Its name.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
    ) {}

    /**
     * The summary of a shop; null for none.
     *
     * @param  ?Shop  $shop  The shop, saved; null for none.
     */
    public static function of(?Shop $shop): ?self
    {
        return $shop === null ? null : new self($shop->publicId(), $shop->name);
    }
}
