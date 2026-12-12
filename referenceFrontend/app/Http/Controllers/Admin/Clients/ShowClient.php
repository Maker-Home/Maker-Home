<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Clients;

use App\ApiClient\ApiPool;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\Lists\Stepping;
use App\Support\Admin\RecordTags;
use App\Support\FrontendWiring;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/clients/{clientId}`: one app's page, which is its form (docs/design.md API-14, ADM-1, readClient),
 * under its head. Opened from the list of apps, whose address its link carries ({@see AppList}), it steps
 * through that list (readClientNeighbors); opened from another page of the admin screens, Back alone leads
 * there ({@see OpenedFrom}); opened any other way, Back alone leads to Apps.
 *
 * Its one section holds its own fields, open and filled in, which the head's Save sends ({@see ChangeClient}):
 * its name and its return addresses; when it was registered and its id are text. A person who may not change
 * apps sees them and Save disabled with the kit's words. Its secret is never here. More holds Remove the app,
 * drawn disabled with the kit's words where the person may not make its call.
 *
 * Where the app is the one this site signs people in through, the client the token in use was issued to
 * (`readCurrentToken`), the page and the remove box say so: removing it revokes this site's key, and taking
 * away one of this site's own return addresses stops signing in at that name, and only the command line puts
 * it back (D185). This site's return addresses are one for each of its own addresses, MH_FRONTEND_ADDRESSES,
 * joined to the return's path, and never one built from the request's Host (API-17).
 */
final readonly class ShowClient
{
    /** The id of the page's form, which the head's Save sends. */
    public const string FORM_ID = 'clientForm';

    /** The head of the page, a part of it. */
    public const string HEAD = 'clientHead';

    /** The part that holds the form. */
    public const string FORM_PART = 'clientDetails';

    /** The parts Save and Discard redraw: the head, with its name, and the part that holds the form. */
    public const string DETAILS = self::HEAD.' '.self::FORM_PART;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $answers  The page when the API refuses.
     * @param  CurrentPerson  $person  The token in use, which names this site's own client, and whether the person may change apps.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  UrlGenerator  $urls  The path of this site's return address, and the list of apps.
     * @param  FrontendWiring  $wiring  This site's own addresses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private AdminResponses $answers,
        private CurrentPerson $person,
        private Stepping $stepping,
        private UrlGenerator $urls,
        private FrontendWiring $wiring,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with where the page was opened from and what the last sending of the form left.
     * @param  string  $clientId  The client's id.
     */
    public function __invoke(Request $request, string $clientId): Response|RedirectResponse
    {
        $opened = OpenedFrom::redirect($request);
        if ($opened !== null) {
            return $opened;
        }
        $this->person->token();
        $client = $this->pool->readClient($clientId)->answer();
        if ($client instanceof Refusal) {
            return $this->answers->refusedPage($client, 'readClient', 'App');
        }

        $token = $this->person->token();
        $returnPath = $this->urls->route('signIn.return', [], false);
        $mayChange = $this->person->mayCall('changeClient');

        return new Response($this->views->make('admin.clients.show', [
            'client' => $client,
            'ownClient' => $token instanceof CurrentToken && $token->clientId === $client->id,
            'ownAddresses' => array_map(static fn (string $address): string => $address.$returnPath, $this->wiring->frontendAddresses()),
            'fieldsOpen' => $mayChange,
            'saveWhyOff' => $mayChange ? null : NoPermission::WORDS,
            'etag' => RecordTags::forForm($request, ChangeClient::FORM, $client->etag),
            // The neighbors are read once the app is given, and only where the list of apps opened it.
            'steps' => $this->stepping->steps($request, AppList::ROUTE, AppList::OPERATION, $clientId, 'admin.clients.show', 'clientId')
                ?? OpenedFrom::backAlone($request, $this->urls->route(AppList::ROUTE), ListClients::TITLE),
            'kept' => OpenedFrom::kept($request),
        ])->render());
    }
}
