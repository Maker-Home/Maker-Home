<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Keys;

use App\ApiClient\Permission;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\PermissionCatalogue;
use App\Services\Admin\RegisteredClients;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/keys/new`: the form that makes an integration key (docs/design.md API-22, PRM-12): its
 * name, the permissions it is given from the catalogue, every one a role can give, its end and how often
 * it is expected to call. A permission the maker's own roles do not give them for every record
 * (`listPersonPermissions`) is drawn disabled, since the API refuses it; where their permissions cannot be
 * read, none is, and the API's refusal says which. A permission no role gives is not offered at all.
 *
 * The mark of a first-party frontend, `system.signIn.pass` (API-13), is not among the other permissions:
 * it is offered on its own, beside the registered client such a key serves, under words that say the key
 * can sign people in. It is offered only where the catalogue holds it and a client is registered that
 * the caller may see; otherwise the form says why it is not. The clients are read only where the
 * catalogue holds the mark. Whether the mark and the client go together is the API's to say.
 *
 * The networks it may be used from, the building network and IP addresses or ranges of its own, are
 * chosen here too (API-22, SEC-60); left blank, it is used from any network.
 */
final readonly class ShowNewIntegrationKey
{
    /**
     * @param  PermissionCatalogue  $catalogue  The permissions a key may be given.
     * @param  RegisteredClients  $clients  The clients a key that passes on sign-ins may serve.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  CurrentPerson  $access  Who is making the key.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private PermissionCatalogue $catalogue,
        private RegisteredClients $clients,
        private AdminAnswers $answers,
        private CurrentPerson $access,
        private Factory $views,
    ) {}

    /**
     * The form.
     */
    public function __invoke(): Response
    {
        $permissions = $this->catalogue->all();
        if ($permissions instanceof Refusal) {
            return $this->answers->refusedPage($permissions, 'listPermissions', 'New API key');
        }

        $forKeys = PermissionCatalogue::forKeys($permissions);
        $mark = self::mark($forKeys);
        $clients = $mark === null ? [] : $this->clients->all();
        $me = $this->access->id();
        $given = $me === null ? [] : $this->catalogue->givenByRoles($me);

        return new Response($this->views->make('admin.keys.new', [
            'permissions' => array_values(array_filter($forKeys, static fn (Permission $permission): bool => $permission !== $mark)),
            'mark' => $mark,
            'clients' => $clients instanceof Refusal ? [] : $clients,
            'clientsRefused' => $clients instanceof Refusal,
            'given' => $given instanceof Refusal ? null : $given,
            'mayManage' => $this->access->holds(PermissionKey::SystemIntegrationKeyManage),
        ])->render());
    }

    /**
     * The mark of a first-party frontend, from the permissions a key may be given.
     *
     * @param  list<Permission>  $permissions  The permissions a key may be given.
     * @return ?Permission Null where the catalogue does not hold it.
     */
    private static function mark(array $permissions): ?Permission
    {
        foreach ($permissions as $permission) {
            if ($permission->key === PermissionKey::SystemSignInPass->value) {
                return $permission;
            }
        }

        return null;
    }
}
