<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Clients;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RegisterClientRequest;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /admin/clients`: register a client (`registerClient`, docs/design.md API-14, API-17), which asks
 * for a fresh proof each time. Its secret is shown on the page that answers this request and on no
 * other: it is never put in the session, a log line or a later page.
 */
final readonly class RegisterClient
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  Back to the form.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private Factory $views,
    ) {}

    /**
     * Register the client and show its secret, once.
     *
     * @param  Request  $request  The form.
     */
    public function __invoke(Request $request): RedirectResponse|Response
    {
        $registered = $this->api->registerClient(new RegisterClientRequest(
            FormInput::text($request, 'name'),
            FormInput::lines($request, 'returnAddresses'),
        ));
        if ($registered instanceof Refusal) {
            return $this->answers->actionRefused($registered, 'registerClient', [], $request);
        }

        return new Response($this->views->make('admin.clients.registered', ['registered' => $registered])->render(), 201);
    }
}
