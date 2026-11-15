<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\CancelEventRegistrationRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\MoneyAmount;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/events/{eventId}/registrations/{eventRegistrationId}/cancellation`: an admin who manages
 * registrations cancels one, with a reason where they give one (docs/design.md ADM-1, EVT-7,
 * `cancelEventRegistration`). The server lets the seat go and gives back the share the event's terms give
 * now; the page then says what was given back. A second press is answered as the first. A refusal comes
 * back to the event's page in the server's words, beside the list.
 */
final readonly class CancelRegistrant
{
    /** The form's name on the event's page, as its refusal names it. */
    public const string FORM = 'cancelRegistrant';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Back to the event's page.
     * @param  UrlGenerator  $urls  The event's page.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Cancel.
     *
     * @param  Request  $request  The form: the reason, which may be empty, and the idempotency key.
     * @param  string  $eventId  The event's id, from the path.
     * @param  string  $eventRegistrationId  The registration's id, from the path.
     */
    public function __invoke(Request $request, string $eventId, string $eventRegistrationId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.events.show', ['eventId' => $eventId]);
        $reason = trim(FormInput::text($request, 'reason'));
        $canceled = $this->api->cancelEventRegistration($eventRegistrationId, new CancelEventRegistrationRequest($reason === '' ? Omitted::Field : $reason), FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($canceled instanceof Refusal) {
            return $this->outcome->refused($request, $canceled, 'cancelEventRegistration', self::FORM, $backTo);
        }
        $back = $canceled->givenBack;

        return $this->outcome->done($request, $backTo, $back === null || $back->amount === 0
            ? 'The registration is canceled.'
            : 'The registration is canceled. '.MoneyAmount::spoken($back->amount, $back->currency).' is given back to the card it was paid with.');
    }
}
