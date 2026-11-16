<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Shops;

use App\ApiClient\Refusal;
use App\ApiClient\Shop;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\Places;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/shops/new` and `GET /admin/shops/{shopId}/rename`: the form that adds a shop or renames one
 * (docs/design.md ACC-29), which asks its name and nothing else. The list opens it in a modal, and it is a
 * page of its own with script off. A new one's form carries an idempotency key, so a second press adds
 * nothing more.
 */
final readonly class ShowShopForm
{
    /**
     * @param  Places  $places  The shop renamed, from the list of shops.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  IdempotencyKeys  $keys  A new one's idempotency key.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private Places $places,
        private AdminAnswers $pages,
        private IdempotencyKeys $keys,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request.
     * @param  ?string  $shopId  The shop renamed, from the path; null for a new one.
     *
     * @throws NotFoundHttpException For a shop the list does not hold.
     */
    public function __invoke(Request $request, ?string $shopId = null): Response
    {
        $shop = null;
        if ($shopId !== null) {
            $shops = $this->places->shops();
            if ($shops instanceof Refusal) {
                return $this->pages->refusedPage($shops, 'listShops', 'Rename the shop');
            }
            $found = array_values(array_filter($shops, static fn (Shop $one): bool => $one->id === $shopId));
            $shop = $found[0] ?? throw new NotFoundHttpException;
        }

        return new Response($this->views->make('admin.shops.form', [
            'shop' => $shop,
            'idempotencyKey' => $shopId === null ? $this->keys->forForm($request, SaveShop::FORM) : null,
        ])->render());
    }
}
