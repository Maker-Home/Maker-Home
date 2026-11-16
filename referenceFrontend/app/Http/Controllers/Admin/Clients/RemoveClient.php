<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Clients;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/clients/{clientId}`: remove a client, which can then no longer send people to the
 * sign-in pages, exchange a code or renew a token (`removeClient`, docs/design.md API-14, D185). It asks
 * for a reauthentication each time.
 */
final readonly class RemoveClient
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  On to the clients, or back to the client.
     * @param  UrlGenerator  $urls  The clients' page.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private UrlGenerator $urls,
    ) {}

    /**
     * Remove the client.
     *
     * @param  Request  $request  The form.
     * @param  string  $clientId  The client's id.
     */
    public function __invoke(Request $request, string $clientId): RedirectResponse
    {
        $removed = $this->api->removeClient($clientId);
        if ($removed instanceof Refusal) {
            return $this->answers->actionRefused($removed, 'removeClient', ['clientId' => $clientId], $request);
        }

        return $this->answers->done($this->urls->route('admin.clients.index'), 'The app was removed.');
    }
}
