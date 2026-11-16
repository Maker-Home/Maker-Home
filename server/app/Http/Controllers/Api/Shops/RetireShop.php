<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Shops;

use App\Http\Resources\Shops\Shop;
use App\Models\Shops\Shop as ShopRecord;
use App\Services\Shops\Shops;
use App\Support\Refusal;

/**
 * Retire a shop (docs/design.md ACC-29): it is kept, and read and listed, and takes no change and no new
 * record. A system admin presses Retire on the Shops page. It is refused while a tool, an area or
 * hardware that is not retired names it. A shop retired already is answered as it is.
 */
final readonly class RetireShop
{
    /**
     * @param  Shops  $shops  The shops.
     */
    public function __construct(private Shops $shops) {}

    /**
     * Retire it.
     *
     * @param  ShopRecord  $shopId  The shop the path named.
     * @return Shop|Refusal A refusal with code `stillInUse` while a tool, an area or hardware names it.
     */
    public function __invoke(ShopRecord $shopId): Shop|Refusal
    {
        $shop = $this->shops->retire($shopId);

        return $shop instanceof Refusal ? $shop : Shop::of($shop);
    }
}
