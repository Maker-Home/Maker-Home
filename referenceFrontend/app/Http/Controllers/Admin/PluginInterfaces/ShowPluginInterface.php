<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\PluginInterfaces;

use App\ApiClient\ApiPool;
use App\ApiClient\PluginInterfaceSpecification;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\IntegrationScreenResponses;
use App\Support\Admin\PluginInterfaceWords;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/plugin-interfaces/{pluginInterfaceId}`: one of the server's plugin interfaces, by its id, read
 * out of the list of them, since the server has no read of one (INT-19).
 *
 * Each typed object of a signature leads to that object. An id the answer does not hold is not found. A
 * refused read is drawn in the page's place.
 */
final readonly class ShowPluginInterface
{
    /**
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
        $answer = $this->pool->readPluginInterfaces()->answer();
        if (! $answer instanceof PluginInterfaceSpecification) {
            return $this->responses->unreadable($answer, 'readPluginInterfaces', ListPluginInterfaces::TITLE);
        }
        foreach ($answer->interfaces as $item) {
            if ($item->id === $pluginInterfaceId) {
                return $this->views->make('admin.pluginInterfaces.show', [
                    'specification' => $answer,
                    'item' => $item,
                    'objects' => PluginInterfaceWords::objectsOf($item, $answer->objects),
                ]);
            }
        }

        throw new NotFoundHttpException;
    }
}
