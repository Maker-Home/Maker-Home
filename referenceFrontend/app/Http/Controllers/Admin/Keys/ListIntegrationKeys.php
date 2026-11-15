<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Keys;

use App\ApiClient\ApiClient;
use App\ApiClient\IntegrationKey;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\RegisteredClients;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/keys`: the integration keys, a page at a time, with when each last called and whether one
 * expected to call has gone quiet (docs/design.md API-22, INT-14), filtered as `listIntegrationKeys`
 * filters: quiet or not, revoked or not, reading personal data or not, outlived its maker or not; each
 * key with how it stands (`state`). A key that passes on sign-ins (`firstParty`, API-13) says so, with
 * the client it serves, named where the caller may list the clients; the clients are read only where a
 * key on the page serves one.
 */
final readonly class ListIntegrationKeys
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  RegisteredClients  $clients  The names of the clients the keys serve.
     * @param  CurrentPerson  $access  Whether the person may make a key.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private RegisteredClients $clients,
        private CurrentPerson $access,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filters and the cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $quiet = FormInput::yesOrNo($request, 'quiet');
        $revoked = FormInput::yesOrNo($request, 'revoked');
        $readsPersonalData = FormInput::yesOrNo($request, 'readsPersonalData');
        $outlivesMaker = FormInput::yesOrNo($request, 'outlivesMaker');
        $keys = $this->api->listIntegrationKeys($quiet, $revoked, $readsPersonalData, $outlivesMaker, FormInput::query($request, 'cursor'));
        if ($keys instanceof Refusal) {
            return $this->answers->refusedPage($keys, 'listIntegrationKeys', 'Integration keys');
        }

        return new Response($this->views->make('admin.keys.index', [
            'keys' => $keys,
            'clientNames' => $this->clients->namesOf(array_map(static fn (IntegrationKey $key): ?string => $key->clientId, $keys->items)),
            'quiet' => $quiet,
            'revoked' => $revoked,
            'readsPersonalData' => $readsPersonalData,
            'outlivesMaker' => $outlivesMaker,
            'mayManage' => $this->access->holds(PermissionKey::SystemIntegrationKeyManage),
        ])->render());
    }
}
