<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\SignInSessions;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Services\Admin\AdminResponses;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RespondsWith;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /admin/sessions/temporary-passwords/{personId}`: set a temporary password for another person
 * (`setTemporaryPassword`, docs/design.md SEC-69), which asks for a recent reauthentication. The server makes
 * the password, and it is shown on the page that answers this request and on no other: it is never put in
 * the session, a log line, a redirect or a later page, and the page is not stored along the way. The form is
 * marked shown once, so the browser sends it itself, never a script, and the page is a whole page, never a
 * part. It takes no idempotency key, since the API keeps no answer of this call. It is offered on the
 * person's page alone, in More, and a refusal leads back there.
 */
#[RespondsWith(PageReason::ShownOnce)]
final readonly class SetTemporaryPassword
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminResponses  $responses  Back to the person's page with a refusal.
     * @param  UrlGenerator  $urls  The person's page.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminResponses $responses,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * Set it and show it, once.
     *
     * @param  Request  $request  The form.
     * @param  string  $personId  The person's id.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse|Response
    {
        $backTo = $this->urls->route('admin.people.show', ['personId' => $personId, ...OpenedFrom::keptOrSent($request)]);
        $set = $this->api->setTemporaryPassword($personId);
        if ($set instanceof Refusal) {
            return $this->responses->actionRefused($set, 'setTemporaryPassword', ['personId' => $personId], $request, $backTo);
        }
        $person = $this->api->readPerson($personId);

        return new Response($this->views->make('admin.people.temporaryPassword', [
            'made' => $set,
            'name' => $person instanceof Refusal ? null : $person->displayName,
            'backTo' => $backTo,
        ])->render(), 200);
    }
}
