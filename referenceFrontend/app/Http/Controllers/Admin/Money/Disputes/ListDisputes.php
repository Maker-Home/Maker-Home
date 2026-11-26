<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Disputes;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/disputes`: the Disputes page (docs/design.md PAY-11, W-16, listDisputes), the newest
 * first, a page of the API's list at a time: the disputes still open, as the page opens, or every one
 * (`show=all`), the operation's one filter. Each leads to its own page. It makes one call.
 */
final readonly class ListDisputes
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
     * @param  Request  $request  The request, with `show` and the page's cursor.
     */
    public function __invoke(Request $request): Response
    {
        $all = FormInput::query($request, 'show') === 'all';
        $cursor = FormInput::query($request, 'cursor');
        $disputes = $this->api->listDisputes($all ? null : true, $cursor, returnTotalSize: true);
        if ($disputes instanceof Refusal) {
            return $this->pages->refusedPage($disputes, 'listDisputes', 'Disputes');
        }

        return new Response($this->views->make('admin.money.disputes.index', [
            'disputes' => $disputes,
            'all' => $all,
            'cursor' => $cursor,
        ])->render());
    }
}
