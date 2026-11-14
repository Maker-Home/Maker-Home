<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Clients;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/clients/{clientId}`: one client, in the form that changes its name and return addresses,
 * and removing it (docs/design.md API-14). Its secret is never here.
 *
 * Where the client is the one this site signs people in through, the client the token in use was issued
 * to (`readCurrentToken`), the page, the form and the remove dialog say so: removing it, or taking away
 * one of this site's own return addresses, stops everyone signing in here, and only the command line puts
 * it back (D185).
 */
final readonly class ShowClient
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  CurrentPerson  $person  The token in use, which names this site's own client.
     * @param  UrlGenerator  $urls  This site's own return addresses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private CurrentPerson $person,
        private UrlGenerator $urls,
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

        $token = $this->person->token();

        return new Response($this->views->make('admin.clients.show', [
            'client' => $client,
            'ownClient' => $token instanceof CurrentToken && $token->clientId === $client->id,
            'ownAddresses' => [$this->urls->route('signIn.return'), $this->urls->route('freshProof.return')],
        ])->render());
    }
}
