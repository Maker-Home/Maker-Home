<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Shops;

use App\Http\Requests\Shops\CreateShopRequest;
use App\Http\Resources\Shops\Shop;
use App\Services\Shops\Shops;

/**
 * Make a shop (docs/design.md ACC-29, D126): a name, whatever the organization calls it. A system admin
 * presses Add shop on the Shops page, and then gives a shop steward a role limited to it. A repeat with
 * the same idempotency key is answered with the first answer and makes nothing.
 */
final readonly class CreateShop
{
    /**
     * @param  Shops  $shops  The shops.
     */
    public function __construct(private Shops $shops) {}

    /**
     * Make it.
     *
     * @param  CreateShopRequest  $request  Its name.
     */
    public function __invoke(CreateShopRequest $request): Shop
    {
        return Shop::of($this->shops->create($request->name()));
    }
}
