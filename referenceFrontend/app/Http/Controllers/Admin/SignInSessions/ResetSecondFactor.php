<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\SignInSessions;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\People\ShowPerson;
use App\Services\Admin\AdminResponses;
use App\Support\Admin\Lists\OpenedFrom;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/sessions/second-factor-resets/{personId}`: reset another person's second factor
 * (`resetSecondFactor`, docs/design.md SEC-61, D118), which asks for a reauthentication each time. It takes
 * effect at once and ends the person's other sign-in sessions; the API refuses one's own. It is offered
 * on the person's page alone (D238), and leads back there.
 */
final readonly class ResetSecondFactor
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminResponses  $responses  Back to the person's page.
     * @param  UrlGenerator  $urls  The person's page.
     */
    public function __construct(
        private ApiClient $api,
        private AdminResponses $responses,
        private UrlGenerator $urls,
    ) {}

    /**
     * Reset the second factor.
     *
     * @param  Request  $request  The form.
     * @param  string  $personId  The person's id.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.people.show', ['personId' => $personId, ...OpenedFrom::keptOrSent($request)]);
        $reset = $this->api->resetSecondFactor($personId);
        if ($reset instanceof Refusal) {
            return $this->responses->actionRefused($reset, 'resetSecondFactor', ['personId' => $personId], $request, $backTo);
        }

        return $this->responses->shown($backTo, ShowPerson::SECOND_FACTOR);
    }
}
