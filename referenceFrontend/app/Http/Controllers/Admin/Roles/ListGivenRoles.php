<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/roles/holdings`: the report of every admin with their roles, when each holding ends and
 * when it was last used, so powers nobody uses can be taken back (docs/design.md PRM-8), a page at a time.
 */
final readonly class ListGivenRoles
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the list's cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $holdings = $this->api->listGivenRoles(null, FormInput::query($request, 'cursor'));
        if ($holdings instanceof Refusal) {
            return $this->answers->refusedPage($holdings, 'listGivenRoles', 'Who holds which role');
        }

        return new Response($this->views->make('admin.roles.holdings', ['holdings' => $holdings])->render());
    }
}
