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
 * `GET /admin/plugin-interfaces`: the index of the server's plugin interfaces (docs/design.md INT-19), for
 * someone writing a plugin, drawn from `listPluginInterfaces` alone: how a plugin is written, then what
 * every plugin implements, the capabilities, those a plugin implements beside its capability and what the
 * core hands a plugin, each a table whose rows lead to the interface's own page (ShowPluginInterface).
 * Every word on it but its headings and its first paragraph is the server's. A refused read is drawn in the
 * page's place.
 */
final readonly class ListPluginInterfaces
{
    /** The page's title, which the page of one interface leads back to. */
    public const string TITLE = 'Plugin interfaces';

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
            return $this->responses->unreadable($answer, 'listPluginInterfaces', self::TITLE);
        }

        return $this->views->make('admin.pluginInterfaces.index', ['interfaces' => $answer]);
    }
}
