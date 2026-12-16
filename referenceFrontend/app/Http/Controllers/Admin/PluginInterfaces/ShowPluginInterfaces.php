<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\PluginInterfaces;

use App\ApiClient\ApiPool;
use App\ApiClient\PluginInterfaceList;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\IntegrationScreenResponses;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * `GET /admin/plugin-interfaces`: the server's plugin interfaces (docs/design.md INT-19), for someone writing a
 * plugin, drawn from `listPluginInterfaces` alone: how a plugin is written, what every plugin implements,
 * each capability's interface, those a plugin implements beside its capability, the objects their methods
 * take and answer, and what the core hands a plugin. Every word on it but its headings and its first
 * paragraph is the server's. A refused read is drawn in the page's place.
 */
final readonly class ShowPluginInterfaces
{
    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  Factory  $views  Blade.
     * @param  IntegrationScreenResponses  $responses  A refused read as a page.
     * @param  CurrentPerson  $person  Who is calling, read first, as every page of the admin screens does.
     */
    public function __construct(
        private ApiPool $pool,
        private Factory $views,
        private IntegrationScreenResponses $responses,
        private CurrentPerson $person,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): View|Response|RedirectResponse
    {
        $this->person->token();
        $answer = $this->pool->listPluginInterfaces()->answer();
        if (! $answer instanceof PluginInterfaceList) {
            return $this->responses->unreadable($answer, 'listPluginInterfaces', 'Plugin interfaces');
        }

        return $this->views->make('admin.pluginInterfaces.show', ['interfaces' => $answer]);
    }
}
