<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\DiscountCodes;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/discountCodes/{discountCodeId}/edit`: the form that edits a discount code (docs/design.md
 * PAY-17, changeDiscountCode), a form's own page that opens in a modal: what it is, its uses in all and for
 * each person, and its days. What it takes off is shown and never changes. It says that a limit lowered
 * below the uses claimed leaves them standing. It makes one call, the code.
 */
final readonly class ShowEditDiscountCode
{
    /** The form's name on its page. */
    public const string FORM = 'editDiscountCode';

    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $discountCodeId  The code's id, from the path.
     */
    public function __invoke(string $discountCodeId): Response
    {
        $code = $this->api->readDiscountCode($discountCodeId);
        if ($code instanceof Refusal) {
            return $this->pages->refusedPage($code, 'readDiscountCode', 'Edit the discount code');
        }

        return new Response($this->views->make('admin.money.discountCodes.edit', ['code' => $code])->render());
    }
}
