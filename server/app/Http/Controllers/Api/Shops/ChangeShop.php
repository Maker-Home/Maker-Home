<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Shops;

use App\Http\Requests\Shops\ChangeShopRequest;
use App\Http\Resources\Shops\Shop;
use App\Models\Shops\Shop as ShopRecord;
use App\Services\Shops\Shops;
use App\Support\Refusal;

/**
 * Rename a shop (docs/design.md ACC-29). A system admin presses Rename on the Shops page. A name that is
 * the one it has changes nothing. A retired shop takes no change.
 */
final readonly class ChangeShop
{
    /**
     * @param  Shops  $shops  The shops.
     */
    public function __construct(private Shops $shops) {}

    /**
     * Rename it.
     *
     * @param  ChangeShopRequest  $request  Its new name.
     * @param  ShopRecord  $shopId  The shop the path named.
     * @return Shop|Refusal A refusal with code `notFound` for a shop that is retired.
     */
    public function __invoke(ChangeShopRequest $request, ShopRecord $shopId): Shop|Refusal
    {
        $shop = $this->shops->rename($shopId, $request->name());

        return $shop instanceof Refusal ? $shop : Shop::of($shop);
    }
}
