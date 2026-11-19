<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Clients;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\FrontendWiring;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/clients/{clientId}`: one client, its name, its id and its return addresses, with changing
 * it (a form's own page, opened in a modal) and removing it (docs/design.md API-14), offered to a person
 * the API says may manage clients. Its secret is never here.
 *
 * Where the client is the one this site signs people in through, the client the token in use was issued
 * to (`readCurrentToken`), the page, the form and the remove box say so: removing it revokes this
 * site's key, and taking away one of this site's own return addresses stops signing in at that name, and
 * only the command line puts it back (D185). This site's return addresses are one for each of its own
 * addresses, MH_FRONTEND_ADDRESSES, joined to the return's path, and never one built from the request's
 * Host (API-17).
 *
 * Edit's save acts in place (public/assets/parts.js): it redraws the page's head, with the name, and the
 * return addresses ({@see self::PARTS}). Remove goes on to the list, a page of its own.
 */
final readonly class ShowClient
{
    /** The parts of the page a change of the client redraws: the head, with its name, and its return addresses. */
    public const string PARTS = 'clientHead clientAddresses';

    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  CurrentPerson  $person  The token in use, which names this site's own client, and whether
     *                                 the person may change and remove clients.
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
        $returnPath = $this->urls->route('signIn.return', [], false);

        return new Response($this->views->make('admin.clients.show', [
            'client' => $client,
            'ownClient' => $token instanceof CurrentToken && $token->clientId === $client->id,
            'mayManage' => $this->person->holds(PermissionKey::SystemClientManage),
            'ownAddresses' => array_map(static fn (string $address): string => $address.$returnPath, $this->wiring->frontendAddresses()),
        ])->render());
    }
}
