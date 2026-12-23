<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Keys;

use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\PermissionCatalogue;
use App\Services\Admin\RegisteredClients;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/keys/new`: the page that makes an integration key, which is its form, under the record head
 * with Back alone and Create where Save stands (API-22, PRM-12, SEC-60).
 *
 * Every field and Create are drawn disabled with the kit's words for a person who may not make keys. The
 * permissions are a tick box form with no Advanced, since a key holds nothing built in. A permission the
 * maker's own roles do not give them for every record is drawn disabled, saying so, since the API refuses
 * it; where their permissions cannot be read, none is, and the API's refusal says which. The mark of a
 * first-party frontend goes with the registered client such a key serves (API-13); where no client is
 * registered, or the caller may not see them, the mark is drawn disabled with words that say why, and the
 * clients are read only where the catalogue holds the mark. Whether the mark and the client go together is
 * the API's to say. The networks the key may be used from are chosen here too; left blank, it is used from
 * any network. Create sends the form to this page's own address, so the dialog that confirms it is you
 * stands over this page, and its answer is the whole page that shows the key once.
 */
final readonly class ShowNewIntegrationKey
{
    /** Why the mark can't be ticked where no client is registered. */
    public const string NO_CLIENT = 'Register the site as an app first.';

    /**
     * @param  PermissionCatalogue  $catalogue  The permissions a key may be given.
     * @param  RegisteredClients  $clients  The clients a key that passes on sign-ins may serve.
     * @param  AdminResponses  $responses  The page when the API refuses.
     * @param  CurrentPerson  $access  Who is making the key.
     * @param  UrlGenerator  $urls  The list of keys, which Back leads to.
     */
    public function __construct(
        private PermissionCatalogue $catalogue,
        private RegisteredClients $clients,
        private AdminResponses $responses,
        private CurrentPerson $access,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with where the page was opened from.
     */
    public function __invoke(Request $request): Response
    {
        $this->access->token();
        // The catalogue and what the person's roles give, together with the organization.
        $this->catalogue->askAll();
        $me = $this->access->id();
        if ($me !== null) {
            $this->catalogue->askGranted($me);
        }
        $grid = $this->catalogue->grid();
        if ($grid instanceof Refusal) {
            return $this->responses->refusedPage($grid, 'listPermissions', 'New API key');
        }

        $mark = $grid->permission(PermissionKey::SystemSignInPass->value);
        $clients = $mark === null ? [] : $this->clients->all();
        $given = $me === null ? [] : $this->catalogue->listGrantedByRoles($me);
        $closed = [];
        if ($mark !== null && ($clients instanceof Refusal || $clients === [])) {
            $closed[$mark->key] = $clients instanceof Refusal ? NoPermission::WORDS : self::NO_CLIENT;
        }

        return new Response($this->views->make('admin.keys.new', [
            'grid' => $grid,
            'mark' => $mark,
            'closed' => $closed,
            'clients' => $clients instanceof Refusal ? [] : $clients,
            'clientsRefused' => $clients instanceof Refusal,
            'given' => $given instanceof Refusal ? null : $given,
            'mayManage' => $this->access->mayCall('makeIntegrationKey'),
            'saveWhyOff' => $this->access->mayCall('makeIntegrationKey') ? null : NoPermission::WORDS,
            'steps' => OpenedFrom::backAlone($request, $this->urls->route(IntegrationKeyList::ROUTE), ShowIntegrationKey::BACK_TO),
        ])->render());
    }
}
