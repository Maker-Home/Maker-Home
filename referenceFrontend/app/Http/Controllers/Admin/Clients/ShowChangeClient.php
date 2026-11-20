<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Clients;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\RecordTags;
use App\Support\FrontendWiring;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/clients/{clientId}/edit`: the form that changes a client's name and return addresses
 * (docs/design.md API-14), a form's own page that the client's page opens in a modal. Where the client is
 * the one this site signs people in through (the client the token in use was issued to), the form names
 * this site's own return addresses, which must stay (D185): one for each of its own addresses,
 * MH_FRONTEND_ADDRESSES, joined to the return's path, and never one built from the request's Host (API-17).
 */
final readonly class ShowChangeClient
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  CurrentPerson  $person  The token in use, which names this site's own client.
     * @param  UrlGenerator  $urls  The path of this site's return address.
     * @param  FrontendWiring  $wiring  This site's own addresses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private CurrentPerson $person,
        private UrlGenerator $urls,
        private FrontendWiring $wiring,
        private Factory $views,
    ) {}

    /**
     * The form.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $clientId  The client's id.
     */
    public function __invoke(Request $request, string $clientId): Response
    {
        $client = $this->api->readClient($clientId);
        if ($client instanceof Refusal) {
            return $this->answers->refusedPage($client, 'readClient', 'Edit the client');
        }

        $token = $this->person->token();
        $returnPath = $this->urls->route('signIn.return', [], false);

        return new Response($this->views->make('admin.clients.edit', [
            'client' => $client,
            'etag' => RecordTags::forForm($request, ChangeClient::FORM, $client->etag),
            'ownClient' => $token instanceof CurrentToken && $token->clientId === $client->id,
            'ownAddresses' => array_map(static fn (string $address): string => $address.$returnPath, $this->wiring->frontendAddresses()),
        ])->render());
    }
}
