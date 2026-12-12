<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Settings;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormFaults;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/settings`: the system's settings, a page at a time by the API's cursor (listSettings,
 * docs/design.md OPS-9, OPS-16), under what the organization calls itself and how it counts time and
 * money (readOrganization), with its logo and the form that sets or removes it (OPS-9,
 * {@see SetOrganizationLogo}), drawn disabled for a person who may not change the settings. A secret
 * shows only whether it is set. Each setting opens its own page, where it is changed, with the list's address
 * ({@see SettingList}), so the page steps through the list.
 */
final readonly class ListSettings
{
    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  OrganizationTime  $time  The organization, and its time zone.
     * @param  AdminFeedback  $feedback  What the page before left.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what the page shows.
     * @param  UrlGenerator  $urls  The pages' addresses.
     * @param  Factory  $views  Blade.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  Session  $session  What the logo's form left.
     * @param  ListRegistry  $lists  The list's declaration.
     * @param  ListBars  $bars  The list's address, which each row's link carries.
     */
    public function __construct(
        private ApiPool $pool,
        private OrganizationTime $time,
        private AdminFeedback $feedback,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
        private Factory $views,
        private CurrentPerson $access,
        private Session $session,
        private ListRegistry $lists,
        private ListBars $bars,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $declared = $this->lists->named(SettingList::ROUTE, SettingList::OPERATION);
        $query = ListReader::read($declared, $request->query->all());
        $cursor = $query->get(ListDeclaration::CURSOR);
        $this->access->token();
        $list = $this->pool->listSettings($cursor, returnTotalSize: true)->answer();
        $refused = $list instanceof Refusal ? $this->refusals->forPerson($list, 'listSettings') : null;
        $faults = FormFaults::fromSession($this->session);

        return new Response($this->views->make('admin.settings.index', [
            'settings' => $list instanceof Refusal ? [] : $list->items,
            'listRefusal' => $refused,
            'listPage' => $list instanceof Refusal ? null : $list,
            'previous' => $list instanceof Refusal || $list->previousCursor === null ? null : $this->urls->route('admin.settings', ['cursor' => $list->previousCursor]),
            'next' => $list instanceof Refusal || $list->nextCursor === null ? null : $this->urls->route('admin.settings', ['cursor' => $list->nextCursor]),
            'first' => $cursor === null ? null : $this->urls->route('admin.settings'),
            'from' => $this->bars->from($declared, $query),
            'organization' => $this->time->organization(),
            'zone' => $this->time->zone(),
            'mayUploadLogo' => $this->access->mayCall('setOrganizationLogo'),
            'done' => $this->feedback->notice(),
            'faults' => $faults,
            'refusal' => $faults->pageRefusal(),
        ])->render(), $refused === null ? 200 : AdminResponses::statusOf($refused));
    }
}
