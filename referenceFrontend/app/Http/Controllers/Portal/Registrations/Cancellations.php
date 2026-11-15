<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Registrations;

use App\ApiClient\ApiClient;
use App\ApiClient\CancelEventRegistrationRequest;
use App\ApiClient\Refusal;
use App\ApiClient\RegistrationCancellation;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\MoneyAmount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * A person cancels their own registration, or their child's (docs/design.md EVT-7, POR-8,
 * `cancelEventRegistration`), from the event's panel or from their page of registrations: the one way
 * both pages cancel. The server lets the seat go and orders back what the event's terms give now; the
 * page then says what was given back, in the amount the server answered. A second press is answered as
 * the first, by the server, and gives nothing more back. A refusal goes back to the page in the server's
 * own words, beside the form that was sent.
 */
final readonly class Cancellations
{
    /** What a page says once a registration is canceled and nothing is given back. */
    public const string DONE = 'Your registration is canceled.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Back to the page.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
    ) {}

    /**
     * Cancel, and go back to a page.
     *
     * @param  Request  $request  The form, with its idempotency key.
     * @param  string  $eventRegistrationId  The registration.
     * @param  string  $form  The form's name on that page, as its refusal names it.
     * @param  string  $backTo  The page's address.
     */
    public function cancel(Request $request, string $eventRegistrationId, string $form, string $backTo): RedirectResponse
    {
        $canceled = $this->api->cancelEventRegistration($eventRegistrationId, new CancelEventRegistrationRequest, FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($canceled instanceof Refusal) {
            return $this->outcome->refused($request, $canceled, 'cancelEventRegistration', $form, $backTo);
        }

        return $this->outcome->done($request, $backTo, self::done($canceled));
    }

    /**
     * What a page says once the server has canceled: that it is canceled, and what is given back.
     *
     * @param  RegistrationCancellation  $canceled  The server's answer.
     */
    public static function done(RegistrationCancellation $canceled): string
    {
        $back = $canceled->givenBack;

        return $back === null || $back->amount === 0
            ? self::DONE
            : self::DONE.' '.MoneyAmount::spoken($back->amount, $back->currency).' is given back to your card.';
    }
}
