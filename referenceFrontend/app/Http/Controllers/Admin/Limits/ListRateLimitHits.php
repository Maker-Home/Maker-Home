<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Limits;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/limits`: each source or target that is over a rate limit now, what counts it and how long
 * until it may call again (docs/design.md SEC-7, SEC-28), filtered by the limit's class, a page at a time.
 */
final readonly class ListRateLimitHits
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
     * @param  Request  $request  The request, with the class and the cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $class = FormInput::query($request, 'rateLimitClass');
        $hits = $this->api->listRateLimitHits($class, FormInput::query($request, 'cursor'), returnTotalSize: true);
        if ($hits instanceof Refusal) {
            return $this->answers->refusedPage($hits, 'listRateLimitHits', 'Limits');
        }

        return new Response($this->views->make('admin.limits.index', ['hits' => $hits, 'rateLimitClass' => $class])->render());
    }
}
