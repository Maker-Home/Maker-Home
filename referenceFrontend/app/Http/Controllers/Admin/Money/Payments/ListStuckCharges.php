<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Payments;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/charges/stuck`: the Stuck charges page (docs/design.md PAY-16, listCharges with
 * `stuck=true`): each charge sent or pending at its payment company past the age the server counts, the
 * newest first, a page of the API's list at a time. Each leads to its own page, where it is settled by
 * hand ({@see ShowCharge}). The Payments page leads here. It makes one call.
 */
final readonly class ListStuckCharges
{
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
     * @param  Request  $request  The request, with the page's cursor.
     */
    public function __invoke(Request $request): Response
    {
        $cursor = FormInput::query($request, 'cursor');
        $charges = $this->api->listCharges(null, true, $cursor, returnTotalSize: true);
        if ($charges instanceof Refusal) {
            return $this->pages->refusedPage($charges, 'listCharges', 'Stuck charges');
        }

        return new Response($this->views->make('admin.money.payments.stuckCharges', [
            'charges' => $charges,
            'cursor' => $cursor,
        ])->render());
    }
}
