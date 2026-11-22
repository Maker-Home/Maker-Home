<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Keys;

use App\ApiClient\ApiClient;
use App\ApiClient\IntegrationKeyState;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\KeyNetworks;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/keys/{integrationKeyId}/edit`: the form that changes a key's name, how often it is
 * expected to call and the networks it may be used from (docs/design.md INT-14, API-22), a form's own page
 * that the key's page opens in a modal. A key tied to a piece of hardware is changed here as any key. A key
 * that is not working, revoked or past its end, is not changed: the browser is sent to the key's page,
 * which says how it stands.
 */
final readonly class ShowChangeIntegrationKey
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  UrlGenerator  $urls  The key's page.
     * @param  CurrentPerson  $access  Whether the person may manage keys.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private UrlGenerator $urls,
        private CurrentPerson $access,
        private Factory $views,
    ) {}

    /**
     * The form, or the key's page for a key that no longer works.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $integrationKeyId  The key's id.
     */
    public function __invoke(Request $request, string $integrationKeyId): Response|RedirectResponse
    {
        $key = $this->api->readIntegrationKey($integrationKeyId);
        if ($key instanceof Refusal) {
            return $this->answers->refusedPage($key, 'readIntegrationKey', 'Edit the key');
        }
        if ($key->state !== IntegrationKeyState::Working) {
            return new RedirectResponse($this->urls->route('admin.keys.show', ['integrationKeyId' => $integrationKeyId]), 303);
        }

        return new Response($this->views->make('admin.keys.edit', [
            'key' => $key,
            'etag' => RecordTags::forForm($request, ChangeIntegrationKey::FORM, $key->etag),
            'drawn' => KeyNetworks::of($key->allowedNetworks),
            'mayManage' => $this->access->holds(PermissionKey::SystemIntegrationKeyManage),
        ])->render());
    }
}
