<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\PluginInterfaces;

use App\ApiClient\ApiPool;
use App\ApiClient\PluginInterfaceList;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\IntegrationScreenResponses;
use App\Support\Admin\PluginInterfaceWords;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/plugin-interfaces/{pluginInterfaceId}`: one of the server's plugin interfaces (docs/design.md
 * INT-19), by its id, read out of `listPluginInterfaces`, which has no read of one: its facts, its doc
 * comment, its methods and its abilities, then the objects its methods take and answer and those they hold,
 * which each typed object of a signature leads to. An id the answer does not hold is not found. A refused
 * read is drawn in the page's place.
 */
final readonly class ShowPluginInterface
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
     *
     * @param  string  $pluginInterfaceId  The interface's id, as the server gives it.
     *
     * @throws NotFoundHttpException Where the server has no interface of that id.
     */
    public function __invoke(string $pluginInterfaceId): View|Response|RedirectResponse
    {
        $this->person->token();
        $answer = $this->pool->listPluginInterfaces()->answer();
        if (! $answer instanceof PluginInterfaceList) {
            return $this->responses->unreadable($answer, 'listPluginInterfaces', ListPluginInterfaces::TITLE);
        }
        foreach ($answer->items as $item) {
            if ($item->id === $pluginInterfaceId) {
                return $this->views->make('admin.pluginInterfaces.show', [
                    'interfaces' => $answer,
                    'item' => $item,
                    'objects' => PluginInterfaceWords::objectsOf($item, $answer->objects),
                ]);
            }
        }

        throw new NotFoundHttpException;
    }
}
