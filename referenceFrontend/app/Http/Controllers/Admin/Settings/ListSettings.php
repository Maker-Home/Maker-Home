<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Settings;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\OrganizationTime;
use App\Services\Admin\SystemScreenAnswers;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\QueryText;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/settings`: the system's settings, a page at a time by the API's cursor (listSettings,
 * docs/design.md OPS-9, OPS-16), under what the organization calls itself and how it counts time and
 * money (readOrganization). A secret shows only whether it is set. Each setting opens its own page,
 * where it is changed.
 */
final readonly class ListSettings
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  OrganizationTime  $time  The organization, and its time zone.
     * @param  SystemScreenAnswers  $answers  What the page before left.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what the page shows.
     * @param  UrlGenerator  $urls  The pages' addresses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private OrganizationTime $time,
        private SystemScreenAnswers $answers,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $cursor = QueryText::of($request, 'cursor');
        $list = $this->api->listSettings($cursor);
        $refused = $list instanceof Refusal ? $this->refusals->forPerson($list, 'listSettings') : null;

        return new Response($this->views->make('admin.settings.index', [
            'settings' => $list instanceof Refusal ? [] : $list->items,
            'listRefusal' => $refused,
            'next' => $list instanceof Refusal || $list->nextCursor === null ? null : $this->urls->route('admin.settings', ['cursor' => $list->nextCursor]),
            'first' => $cursor === null ? null : $this->urls->route('admin.settings'),
            'organization' => $this->time->organization(),
            'zone' => $this->time->zone(),
            'done' => $this->answers->done(),
            'refusal' => $this->answers->refusal(),
        ])->render(), $refused === null ? 200 : AdminAnswers::statusOf($refused));
    }
}
