<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Clients;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/clients/{clientId}`: one client, in the form that changes its name and return addresses,
 * and removing it (docs/design.md API-14). Its secret is never here.
 */
final readonly class ShowClient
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
     * @param  string  $clientId  The client's id.
     */
    public function __invoke(string $clientId): Response
    {
        $client = $this->api->readClient($clientId);
        if ($client instanceof Refusal) {
            return $this->answers->refusedPage($client, 'readClient', 'Client');
        }

        return new Response($this->views->make('admin.clients.show', ['client' => $client])->render());
    }
}
