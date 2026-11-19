<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Clients;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RegisterClientRequest;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /admin/clients`: register a client (`registerClient`, docs/design.md API-14, API-17), which asks
 * for a recent reauthentication. Its secret is shown on the page that answers this request and on no
 * other: it is never put in the session, a log line or a later page.
 *
 * The form's page is also shown in a modal over the list (public/assets/modal.js). A refusal goes back
 * to the form's own page, never to the page under the modal, so the modal draws the form again with the
 * refusal. The form is marked shown once, so the browser sends it itself, never the modal's script: the
 * page that shows the secret, or the one dialog that confirms it is you where the API asks for it first, is
 * a whole page, never a modal's.
 */
final readonly class RegisterClient
{
    /** The form's name on its page. */
    public const string FORM = 'client';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Back to the form, or on to the dialog that confirms it is you.
     * @param  UrlGenerator  $urls  The form's own page.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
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
            return $this->outcome->refused($request, $registered, 'registerClient', self::FORM, $this->urls->route('admin.clients.new'), []);
        }

        return new Response($this->views->make('admin.clients.registered', ['registered' => $registered])->render(), 201);
    }
}
