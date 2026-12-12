<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Limits;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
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
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $responses  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private AdminResponses $responses,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the class and the cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $this->access->token();
        $class = FormInput::query($request, 'rateLimitClass');
        $hits = $this->pool->listRateLimitHits($class, FormInput::query($request, 'cursor'), returnTotalSize: true)->answer();
        if ($hits instanceof Refusal) {
            return $this->responses->refusedPage($hits, 'listRateLimitHits', 'Limits');
        }

        return new Response($this->views->make('admin.limits.index', ['hits' => $hits, 'rateLimitClass' => $class])->render());
    }
}
