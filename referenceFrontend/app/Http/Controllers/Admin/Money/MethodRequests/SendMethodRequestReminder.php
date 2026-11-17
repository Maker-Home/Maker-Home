<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\MethodRequests;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\FormOutcome;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/methodRequests/{methodRequestId}/reminders`: send a person who has not saved a payment
 * method the request's message once more, with a new link (docs/design.md PAY-49, sendMethodRequestReminder).
 * The press carries its idempotency key, so a second press sends nothing more. Back on the list, where a
 * refusal is drawn above the list in the API's words.
 */
final readonly class SendMethodRequestReminder
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The list.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The press, with its idempotency key.
     * @param  string  $methodRequestId  The request's id, from the path.
     */
    public function __invoke(Request $request, string $methodRequestId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.methodRequests.index');
        $sent = $this->api->sendMethodRequestReminder($methodRequestId, MoneyForms::key($request));
        if ($sent instanceof Refusal) {
            return $this->outcome->refused($request, $sent, 'sendMethodRequestReminder', ListMethodRequests::reminderForm($methodRequestId), $backTo);
        }

        return $this->outcome->done($request, $backTo, 'A reminder is on its way to '.$sent->person->name.'.');
    }
}
