<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Clients;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/clients`: the frontends and apps registered to send people to the sign-in pages
 * (docs/design.md API-14), a page at a time. Registering one is drawn enabled where the person may call
 * registerClient.
 */
final readonly class ListClients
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
        $clients = $this->api->listClients(FormInput::query($request, 'cursor'), returnTotalSize: true);
        if ($clients instanceof Refusal) {
            return $this->answers->refusedPage($clients, 'listClients', 'Apps');
        }

        return new Response($this->views->make('admin.clients.index', ['clients' => $clients])->render());
    }
}
