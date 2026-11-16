<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Shops;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeShopRequest;
use App\ApiClient\CreateShopRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/shops` and `PATCH /admin/shops/{shopId}`: add a shop or rename one (docs/design.md ACC-29),
 * from its form, and go back to the list. A refusal goes back to the form in the API's words.
 */
final readonly class SaveShop
{
    /** The form's name on its page. */
    public const string FORM = 'shop';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The list and the form.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `name` and a new one's idempotency key.
     * @param  ?string  $shopId  The shop renamed, from the path; null for a new one.
     */
    public function __invoke(Request $request, ?string $shopId = null): RedirectResponse
    {
        $name = FormInput::text($request, 'name');
        $saved = $shopId === null
            ? $this->api->createShop(new CreateShopRequest($name), FormInput::text($request, IdempotencyKeys::FIELD))
            : $this->api->changeShop($shopId, new ChangeShopRequest($name));
        if ($saved instanceof Refusal) {
            $backTo = $shopId === null ? $this->urls->route('admin.shops.new') : $this->urls->route('admin.shops.rename', ['shopId' => $shopId]);

            return $this->outcome->refused($request, $saved, $shopId === null ? 'createShop' : 'changeShop', self::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('admin.shops.index'), $shopId === null ? 'Shop added. Give a shop steward a role limited to it.' : 'Shop renamed.');
    }
}
