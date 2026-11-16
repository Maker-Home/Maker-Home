<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Shops;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/shops/{shopId}`: retire a shop (docs/design.md ACC-29), sent from the "are you sure" box
 * of its row, and go back to the list. A shop that still has tools, areas or hardware is refused, and the
 * API's words say so at the top of the list.
 */
final readonly class RetireShop
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The list.
     * @param  AdminAnswers  $answers  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private AdminAnswers $answers,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The box's form.
     * @param  string  $shopId  The shop's id, from the path.
     */
    public function __invoke(Request $request, string $shopId): RedirectResponse
    {
        $retired = $this->api->retireShop($shopId);
        if ($retired instanceof Refusal) {
            return $this->answers->actionRefused($retired, 'retireShop', ['shopId' => $shopId], $request);
        }

        return $this->answers->done($this->urls->route('admin.shops.index'), 'Shop retired. It stays on the list as retired.');
    }
}
