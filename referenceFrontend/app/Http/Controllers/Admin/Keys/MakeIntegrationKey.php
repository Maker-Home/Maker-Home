<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Keys;

use App\ApiClient\ApiClient;
use App\ApiClient\MakeIntegrationKeyRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /admin/keys`: make an integration key (`makeIntegrationKey`, docs/design.md API-22, PRM-12),
 * which asks for a fresh proof each time. The key is shown on the page that answers this request and on
 * no other: it is never put in the session, a log line or a later page, and the page is not stored
 * along the way.
 *
 * A client is sent where one was chosen, for a key given the mark of a first-party frontend
 * (`system.signIn.pass`, API-13, API-17); an empty choice sends none. Whether the mark and the client go
 * together is the API's to say, and its refusal names the field.
 */
final readonly class MakeIntegrationKey
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  Back to the form.
     * @param  OrganizationTime  $moments  Reads the end in the organization's zone.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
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
        $endsAt = $this->moments->fromField(FormInput::text($request, 'endsAt'), 'endsAt');
        if ($endsAt instanceof ShownRefusal) {
            return $this->answers->back($endsAt, $request);
        }
        $every = FormInput::wholeNumber($request, 'expectedEverySeconds', 'How often it calls is a number of seconds.');
        if ($every instanceof ShownRefusal) {
            return $this->answers->back($every, $request);
        }
        $made = $this->api->makeIntegrationKey(new MakeIntegrationKeyRequest(
            FormInput::text($request, 'name'),
            FormInput::values($request, 'permissions'),
            $endsAt ?? Omitted::Field,
            $every ?? Omitted::Field,
            FormInput::filled($request, 'clientId') ?? Omitted::Field,
        ));
        if ($made instanceof Refusal) {
            return $this->answers->actionRefused($made, 'makeIntegrationKey', [], $request);
        }

        return new Response($this->views->make('admin.keys.made', ['made' => $made, 'heading' => 'The key was made'])->render(), 201);
    }
}
