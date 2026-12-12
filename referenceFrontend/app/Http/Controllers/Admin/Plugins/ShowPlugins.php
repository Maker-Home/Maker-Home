<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Plugins;

use App\ApiClient\ApiPool;
use App\ApiClient\Capability;
use App\ApiClient\PluginList;
use App\ApiClient\PluginState;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\IntegrationScreenResponses;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The plugins (docs/design.md ADM-4, INT-2, INT-15, R575): every plugin whose directory is in place and
 * that the API shows the person something of, with its capability, and its state and its recent faults
 * where the person may see its settings, by `listPlugins`, filtered by capability and state as the
 * operation takes them, a page at a time by the API's cursor. The filter by state is drawn only for a
 * person the API says may see plugins' settings, since it filters by a field nobody else is shown
 * (docs/design.md SEC-10): the states to filter by are then every state, and otherwise none.
 */
final readonly class ShowPlugins
{
    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  Factory  $views  Blade.
     * @param  IntegrationScreenResponses  $responses  A refused read as a page.
     * @param  UrlGenerator  $urls  The pages' addresses.
     * @param  CurrentPerson  $permissions  Whether the person is shown plugins' states.
     * @param  ListRegistry  $lists  The list as it declares itself.
     * @param  ListBars  $bars  The list's address, which each plugin's link carries.
     */
    public function __construct(
        private ApiPool $pool,
        private Factory $views,
        private IntegrationScreenResponses $responses,
        private UrlGenerator $urls,
        private CurrentPerson $permissions,
        private ListRegistry $lists,
        private ListBars $bars,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with `capability`, `state` and `cursor` in its query.
     */
    public function __invoke(Request $request): View|Response|RedirectResponse
    {
        $capability = Capability::tryFrom(FormInput::query($request, 'capability') ?? '');
        $state = PluginState::tryFrom(FormInput::query($request, 'state') ?? '');
        $this->permissions->token();
        $answer = $this->pool->listPlugins($capability, $state, FormInput::query($request, 'cursor'), returnTotalSize: true)->answer();
        if (! $answer instanceof PluginList) {
            return $this->responses->unreadable($answer, 'listPlugins', 'Plugins');
        }
        $filters = array_filter(['capability' => $capability?->value, 'state' => $state?->value]);
        $list = $this->lists->named(InstalledPluginList::ROUTE, InstalledPluginList::OPERATION);

        return $this->views->make('admin.plugins.index', [
            'plugins' => $answer->items,
            'capability' => $capability,
            'state' => $state,
            'states' => $this->permissions->mayCall('listPlugins') ? PluginState::cases() : [],
            'listPage' => $answer,
            'from' => $this->bars->from($list, ListReader::read($list, $request->query->all())),
            'firstPage' => $this->urls->route('admin.plugins', $filters),
            'previousPage' => $answer->previousCursor === null ? null : $this->urls->route('admin.plugins', [...$filters, 'cursor' => $answer->previousCursor]),
            'nextPage' => $answer->nextCursor === null ? null : $this->urls->route('admin.plugins', [...$filters, 'cursor' => $answer->nextCursor]),
        ]);
    }
}
