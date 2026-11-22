<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Keys;

use App\ApiClient\ApiClient;
use App\ApiClient\MakeIntegrationKeyRequest;
use App\ApiClient\MakeIntegrationKeyRequestAllowedNetworks;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormInput;
use App\Support\Admin\KeyNetworks;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /admin/keys`: make an integration key (`makeIntegrationKey`, docs/design.md API-22, PRM-12),
 * which asks for a recent reauthentication. The key is shown on the page that answers this request and on
 * no other: it is never put in the session, a log line or a later page, and the page is not stored
 * along the way.
 *
 * The form's page is also shown in a modal over the list (public/assets/modal.js). A refusal goes back
 * to the form's own page, never to the page under the modal, so the modal draws the form again with the
 * refusal. The form is marked shown once, so the browser sends it itself, never the modal's script: the
 * page that shows the key, or the one dialog that confirms it is you where the API asks for it first, is a
 * whole page, never a modal's, and nothing of it can be opened again.
 *
 * A client is sent where one was chosen, for a key given the mark of a first-party frontend
 * (`system.signIn.pass`, API-13, API-17); an empty choice sends none. Whether the mark and the client go
 * together is the API's to say, and its refusal names the field.
 *
 * The networks it may be used from are sent where the building network is ticked or an address or range
 * is given ({@see KeyNetworks}); both left blank send none, so the key is used from any network.
 */
final readonly class MakeIntegrationKey
{
    /** The form's name on its page. */
    public const string FORM = 'key';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Back to the form, or on to the dialog that confirms it is you.
     * @param  AdminFeedback  $feedback  Where a refusal found before the API is asked is kept for the form.
     * @param  UrlGenerator  $urls  The form's own page.
     * @param  OrganizationTime  $moments  Reads the end in the organization's zone.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
        private UrlGenerator $urls,
        private OrganizationTime $moments,
        private Factory $views,
    ) {}

    /**
     * Make the key and show it, once.
     *
     * @param  Request  $request  The form.
     */
    public function __invoke(Request $request): RedirectResponse|Response
    {
        $backTo = $this->urls->route('admin.keys.new');
        $expiresAt = $this->moments->fromField(FormInput::text($request, 'expiresAt'), 'expiresAt');
        if ($expiresAt instanceof ShownRefusal) {
            return $this->backToForm($expiresAt, $request, $backTo);
        }
        $every = FormInput::wholeNumber($request, 'heartbeatIntervalSeconds', 'Enter a whole number of seconds.');
        if ($every instanceof ShownRefusal) {
            return $this->backToForm($every, $request, $backTo);
        }
        $networks = KeyNetworks::sent($request);
        $made = $this->api->makeIntegrationKey(new MakeIntegrationKeyRequest(
            FormInput::text($request, 'name'),
            FormInput::values($request, 'permissions'),
            $expiresAt ?? Omitted::Field,
            $every ?? Omitted::Field,
            FormInput::filled($request, 'clientId') ?? Omitted::Field,
            allowedNetworks: $networks->any() ? Omitted::Field : new MakeIntegrationKeyRequestAllowedNetworks($networks->buildingNetwork, $networks->ranges),
        ));
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'makeIntegrationKey', self::FORM, $backTo, []);
        }

        return new Response($this->views->make('admin.keys.made', ['made' => $made, 'heading' => 'The key was created', 'fromHardware' => false])->render(), 201);
    }

    /**
     * Back to the form's own page with a refusal found before the API was asked, and what was typed.
     *
     * @param  ShownRefusal  $refusal  What is wrong.
     * @param  Request  $request  The form.
     * @param  string  $backTo  The form's own page.
     */
    private function backToForm(ShownRefusal $refusal, Request $request, string $backTo): RedirectResponse
    {
        $this->feedback->refused($refusal, self::FORM);
        $request->flashExcept(['_token']);

        return new RedirectResponse($backTo, 303);
    }
}
