<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Keys;

use App\ApiClient\ApiClient;
use App\ApiClient\Permission;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\PermissionCatalogue;
use App\Services\Admin\RegisteredClients;
use App\Support\FrontendWiring;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/keys/{integrationKeyId}`: one integration key (docs/design.md API-22, INT-14): what it
 * holds, when it last called, and, for a person the API says may manage keys, changing its name and how
 * often it is expected to call (a form's own page, opened in a modal), and revoking and replacing it.
 * Its value is never here: it was shown once, when it was made. Its maker, whose powers a key given
 * chosen permissions shares (R71), is named as the key's answer names them, and otherwise shown as
 * someone the caller may not see. A key's end is set when it is made: the page says so beside it (R131),
 * and a key past its end is offered neither a change nor a replacement, which the API refuses. Each
 * permission it was given and can use now is named by its meaning from the catalogue, and by its key
 * where the catalogue cannot be read or does not hold it. The key's recent unusual uses are listed as
 * the answer gives them (SEC-28), to be judged before it is revoked.
 *
 * Where the key is this site's own, the one it sends on every call (API-17), told by the short public
 * id that the key's text carries, the page and both boxes say that replacing or revoking it stops every
 * page of this site.
 *
 * A key that passes on sign-ins, the mark of a first-party frontend (`firstParty`, API-13), says so in
 * plain words, with the client it serves (`clientId`), named where the caller may list the clients and
 * shown by its id otherwise. For this site's own key that carries the mark, the box that revokes it
 * names the command that makes its replacement for the same client.
 *
 * Edit's save and Revoke act in place (public/assets/parts.js): each redraws the page's head, with its
 * actions, and what the key is ({@see self::PARTS}). Replace is a page of its own, since its answer shows
 * the new value once.
 */
final readonly class ShowIntegrationKey
{
    /** The parts of the page a change of the key redraws: the head, with its name and its actions, and what the key is. */
    public const string PARTS = 'keyHead keyFacts';

    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  FrontendWiring  $wiring  This site's own key, by its public id.
     * @param  RegisteredClients  $clients  The name of the client a key serves.
     * @param  CurrentPerson  $access  Whether the person may change, replace and revoke keys.
     * @param  PermissionCatalogue  $catalogue  Each permission's meaning.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private FrontendWiring $wiring,
        private RegisteredClients $clients,
        private CurrentPerson $access,
        private PermissionCatalogue $catalogue,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $integrationKeyId  The key's id.
     */
    public function __invoke(string $integrationKeyId): Response
    {
        $key = $this->api->readIntegrationKey($integrationKeyId);
        if ($key instanceof Refusal) {
            return $this->answers->refusedPage($key, 'readIntegrationKey', 'API key');
        }

        return new Response($this->views->make('admin.keys.show', [
            'key' => $key,
            'maker' => $key->madeBy,
            'ownKey' => $key->publicId === $this->wiring->frontendKeyId(),
            'meanings' => $this->meanings(),
            'mayManage' => $this->access->holds(PermissionKey::SystemIntegrationKeyManage),
            'clientName' => $key->clientId === null ? null : ($this->clients->namesOf([$key->clientId])[$key->clientId] ?? null),
        ])->render());
    }

    /**
     * Each permission's meaning, by its key: none where the catalogue cannot be read, so the page names
     * each permission by its key.
     *
     * @return array<string, string>
     */
    private function meanings(): array
    {
        $permissions = $this->catalogue->all();
        if ($permissions instanceof Refusal) {
            return [];
        }

        return array_column(array_map(static fn (Permission $permission): array => [$permission->key, $permission->meaning], $permissions), 1, 0);
    }
}
