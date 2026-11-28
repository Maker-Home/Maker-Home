<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Courses\ChangeCourse;
use App\Services\Admin\AdminAnswers;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/sessions/secondFactorResets/{personId}`: reset another person's second factor
 * (`resetSecondFactor`, docs/design.md SEC-61, D118), which asks for a reauthentication each time. It takes
 * effect at once and ends the person's other sign-in sessions; the API refuses one's own. It is offered
 * on the person's page alone (D238), and leads back there.
 */
final readonly class ResetSecondFactor
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  Back to the person's page.
     * @param  UrlGenerator  $urls  The person's page.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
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
        $backTo = $this->urls->route('admin.people.show', ['personId' => $personId, ...ChangeCourse::listOf($request)]);
        $reset = $this->api->resetSecondFactor($personId);
        if ($reset instanceof Refusal) {
            return $this->answers->actionRefused($reset, 'resetSecondFactor', ['personId' => $personId], $request, $backTo);
        }

        return $this->answers->done($backTo, 'The second factor was reset. The person sets up a new one when they next sign in, and has been told.');
    }
}
