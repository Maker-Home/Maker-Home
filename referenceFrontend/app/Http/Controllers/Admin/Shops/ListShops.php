<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Shops;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/shops`: the Shops page (docs/design.md ACC-29, D126): a page of the API's list, by name,
 * retired ones marked. Add shop, Rename and Retire are drawn where the person may manage shops, which a
 * system admin may and a shop steward may not.
 */
final readonly class ListShops
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the page's cursor.
     */
    public function __invoke(Request $request): Response
    {
        $cursor = FormInput::query($request, 'cursor');
        $shops = $this->api->listShops($cursor);
        if ($shops instanceof Refusal) {
            return $this->pages->refusedPage($shops, 'listShops', 'Shops');
        }

        return new Response($this->views->make('admin.shops.index', [
            'shops' => $shops,
            'cursor' => $cursor,
            'mayManage' => $this->access->holds(PermissionKey::AccessShopManage),
        ])->render());
    }
}
