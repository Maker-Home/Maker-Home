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
use App\Support\Admin\RecordTags;
use App\Support\Portal\OnItsWayWords;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * A person cancels their own registration, their child's, or one they registered and paid for another
 * person (docs/design.md EVT-7, POR-8, `cancelEventRegistration`), from the event's panel, from their page
 * of registrations or from a person's page of their family account: the one way those pages cancel. The server lets the seat go and orders back what the event's terms give now; the
 * page then says what is refunded and what was added to the person's credit, in the amounts the server
 * answered, and that the materials fee is not refunded where the server says the cancel came after the
 * time from which it is kept (EVT-7). A second press is answered as
 * the first, by the server, and gives nothing more back. The notice says it is canceled, and the part the
 * press redraws says the rest ({@see REFUNDED}). A refusal goes back to the page in the server's
 * own words, beside the form that was sent. Where later registrations of the person rest on this one
 * (CERT-5), the box that confirms says so and sends {@see LaterCancels::FIELD}: the cancel then says to
 * cancel them too, and the page says which were. A cancel the server refuses as `registrationsRestOnThis`
 * goes back to the page with its box open and the warning built from what the refusal names
 * ({@see LaterCancels}); its next press carries a new idempotency key.
 */
final readonly class Cancellations
{
    /** What a page says once a registration is canceled and nothing is given back. */
    public const string DONE = 'Registration canceled';

    /** The name under which a cancel keeps, for the part it redraws, what was given back and what else went with it. */
    public const string REFUNDED = 'registrationRefunded';

    /** What a page says once it is canceled after the time from which the materials fee is kept (EVT-7). */
    public const string FEE_KEPT = 'The materials fee is not refunded.';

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
     * @param  Request  $request  The form, with its idempotency key and the registration's version tag it was drawn with ({@see RecordTags}).
     * @param  string  $eventRegistrationId  The registration.
     * @param  string  $form  The form's name on that page, as its refusal names it.
     * @param  string  $backTo  The page's address.
     * @param  ?ApiClient  $api  The API to cancel with: the link's, for the page a link opens; null for the person's own.
     * @param  string  $done  What the page says first once it is canceled: {@see DONE} for the person's own.
     */
    public function cancel(Request $request, string $eventRegistrationId, string $form, string $backTo, ?ApiClient $api = null, string $done = self::DONE): RedirectResponse
    {
        $api ??= $this->api;
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'cancelEventRegistration', $form, $backTo);
        }
        $withLater = FormInput::ticked($request, LaterCancels::FIELD);
        $named = [];
        if ($withLater) {
            $read = $api->readEventRegistration($eventRegistrationId);
            $named = $read instanceof Registration ? OnItsWayWords::named($read->heldUp) : [];
        }
        $canceled = $api->cancelEventRegistration($eventRegistrationId, new CancelEventRegistrationRequest(cancelLater: $withLater ? true : Omitted::Field), $etag, FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($canceled instanceof Refusal) {
            $later = $canceled->error->heldUp ?? [];
            if ($canceled->error->code === RefusalCode::RegistrationsRestOnThis->value && $later !== []) {
                $this->later->remember($eventRegistrationId, $later);

                return new RedirectResponse($backTo, 303);
            }

            return $this->outcome->refused($request, $canceled, 'cancelEventRegistration', $form, $backTo);
        }

        $refunded = self::refundLine($canceled, $named);
        if ($refunded !== null) {
            $this->outcome->keep(self::REFUNDED, ['words' => $refunded]);
        }

        return $this->outcome->done($request, $backTo, self::DONE);
    }

    /**
     * What the part the cancel redraws says beside the canceled registration (<x-kept-line>): what is being
     * refunded to the payment method used, what was added to the person's credit where it could not go back
     * that way, that the materials fee is not refunded, and which later registrations were canceled with it.
     * Each amount is the server's.
     *
     * @param  RegistrationCancellation  $canceled  The server's answer.
     * @param  list<array{title: string, day: string}>  $later  The later registrations canceled with it; empty for none.
     * @return ?string Null where the cancel gave nothing back and took nothing else with it.
     */
    public static function refundLine(RegistrationCancellation $canceled, array $later = []): ?string
    {
        $words = [];
        $back = $canceled->givenBack;
        if ($back !== null && $back->amount > 0) {
            $words[] = MoneyAmount::shown($back->amount, $back->currency).' is being refunded to the payment method you used.';
        }
        $credit = $canceled->heldAsCredit;
        if ($credit !== null && $credit->amount > 0) {
            $words[] = MoneyAmount::shown($credit->amount, $credit->currency).' was added to your credit. It shows on your Billing page.';
        }
        $keptFrom = $canceled->registration->materialsFeeKeptFrom;
        $canceledAt = $canceled->registration->canceledAt;
        if ($keptFrom !== null && $canceledAt !== null && $canceledAt >= $keptFrom) {
            $words[] = self::FEE_KEPT;
        }
        $too = OnItsWayWords::canceledToo($later);
        if ($too !== null) {
            $words[] = $too;
        }

        return $words === [] ? null : implode(' ', $words);
    }
}
