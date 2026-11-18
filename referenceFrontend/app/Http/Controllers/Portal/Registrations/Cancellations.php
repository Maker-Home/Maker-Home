<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Registrations;

use App\ApiClient\ApiClient;
use App\ApiClient\CancelEventRegistrationRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\Registration;
use App\ApiClient\RegistrationCancellation;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\MoneyAmount;
use App\Support\Portal\OnItsWayWords;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * A person cancels their own registration, or their child's (docs/design.md EVT-7, POR-8,
 * `cancelEventRegistration`), from the event's panel or from their page of registrations: the one way
 * both pages cancel. The server lets the seat go and orders back what the event's terms give now; the
 * page then says what was given back, in the amount the server answered. A second press is answered as
 * the first, by the server, and gives nothing more back. A refusal goes back to the page in the server's
 * own words, beside the form that was sent. Where later registrations of the person rest on this one
 * (CERT-5), the box that confirms says so and sends {@see LaterCancels::FIELD}: the cancel then says to
 * cancel them too, and the page says which were. A cancel the server refuses as `registrationsRestOnThis`
 * goes back to the page with its box open and the warning built from what the refusal names
 * ({@see LaterCancels}); its next press carries a new idempotency key.
 */
final readonly class Cancellations
{
    /** What a page says once a registration is canceled and nothing is given back. */
    public const string DONE = 'Your registration is canceled.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Back to the page.
     * @param  LaterCancels  $later  The later registrations a refusal names, for the page drawn next.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private LaterCancels $later,
    ) {}

    /**
     * Cancel, and go back to a page.
     *
     * @param  Request  $request  The form, with its idempotency key.
     * @param  string  $eventRegistrationId  The registration.
     * @param  string  $form  The form's name on that page, as its refusal names it.
     * @param  string  $backTo  The page's address.
     * @param  ?ApiClient  $api  The API to cancel with: the link's, for the page a link opens; null for the person's own.
     */
    public function cancel(Request $request, string $eventRegistrationId, string $form, string $backTo, ?ApiClient $api = null): RedirectResponse
    {
        $api ??= $this->api;
        $withLater = FormInput::ticked($request, LaterCancels::FIELD);
        $named = [];
        if ($withLater) {
            $read = $api->readEventRegistration($eventRegistrationId);
            $named = $read instanceof Registration ? OnItsWayWords::named($read->heldUp) : [];
        }
        $canceled = $api->cancelEventRegistration($eventRegistrationId, new CancelEventRegistrationRequest(cancelLater: $withLater ? true : Omitted::Field), FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($canceled instanceof Refusal) {
            $later = $canceled->error->heldUp ?? [];
            if ($canceled->error->code === RefusalCode::RegistrationsRestOnThis->value && $later !== []) {
                $this->later->remember($eventRegistrationId, $later);

                return new RedirectResponse($backTo, 303);
            }

            return $this->outcome->refused($request, $canceled, 'cancelEventRegistration', $form, $backTo);
        }

        return $this->outcome->done($request, $backTo, self::done($canceled, $named));
    }

    /**
     * What a page says once the server has canceled: that it is canceled, what is given back, and which
     * later registrations were canceled with it.
     *
     * @param  RegistrationCancellation  $canceled  The server's answer.
     * @param  list<array{title: string, day: string}>  $later  The later registrations canceled with it; empty for none.
     */
    public static function done(RegistrationCancellation $canceled, array $later = []): string
    {
        $back = $canceled->givenBack;
        $done = $back === null || $back->amount === 0
            ? self::DONE
            : self::DONE.' '.MoneyAmount::shown($back->amount, $back->currency).' is refunded to your card.';
        $too = OnItsWayWords::canceledToo($later);

        return $too === null ? $done : $done.' '.$too;
    }
}
