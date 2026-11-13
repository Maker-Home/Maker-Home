<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Clients;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeClientRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/clients/{clientId}`: change a client's name and the addresses it may send people back
 * to (`changeClient`, docs/design.md API-14), which asks for a fresh proof each time.
 */
final readonly class ChangeClient
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  Back to the client.
     * @param  UrlGenerator  $urls  The client's page.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private UrlGenerator $urls,
    ) {}

    /**
     * Change the client.
     *
     * @param  Request  $request  The form.
     * @param  string  $clientId  The client's id.
     */
    public function __invoke(Request $request, string $clientId): RedirectResponse
    {
        $changed = $this->api->changeClient($clientId, new ChangeClientRequest(
            FormInput::text($request, 'name'),
            FormInput::lines($request, 'returnAddresses'),
        ));
        if ($changed instanceof Refusal) {
            return $this->answers->actionRefused($changed, 'changeClient', ['clientId' => $clientId], $request);
        }

        return $this->answers->done($this->urls->route('admin.clients.show', ['clientId' => $clientId]), 'The client was changed.');
    }
}
