<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\CancelEventRegistrationRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\Registration;
use App\Http\Controllers\Admin\Courses\ChangeCourse;
use App\Http\Controllers\Portal\Registrations\LinkedCancels;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\MoneyAmount;
use App\Support\Admin\RecordTags;
use App\Support\Portal\OnItsWayWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/events/{eventId}/registrations/{eventRegistrationId}/cancellation`: an admin who manages
 * registrations cancels one, with a reason where they give one (docs/design.md ADM-1, EVT-7,
 * `cancelEventRegistration`). The server lets the seat go and gives back the share the event's terms give
 * now; the page then says what was given back. A second press is answered as the first. A refusal comes
 * back to the event's page in the server's words, beside the list. It goes with the version tag of the
 * registration's row as the list drew it ({@see RecordTags}). Where registrations of the person are linked
 * to it (CERT-5), the box says which and sends {@see LinkedCancels::FIELD}, so the cancel takes them too,
 * each as an admin's cancel, and the page says what was given back for each. A refusal `cancelsLinked`,
 * where the list changed since the row was drawn, brings the box back open with the warning.
 */
final readonly class CancelRegistrant
{
    /** The form's name on the event's page, as its refusal names it. */
    public const string FORM = 'cancelRegistrant';

    /** The name under which a cancel keeps what it refunded, for the list of who is registered it redraws. */
    public const string REFUNDED = 'registrantRefunded';

    /**
     * The name of one row's form, as its refusal names it and as its idempotency key is kept: each row
     * has its own, so a key kept for one row after an unsure refusal is never sent for another.
     *
     * @param  string  $eventRegistrationId  The registration.
     */
    public static function form(string $eventRegistrationId): string
    {
        return self::FORM.'-'.$eventRegistrationId;
    }

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Back to the event's page.
     * @param  UrlGenerator  $urls  The event's page.
     * @param  LinkedCancels  $linked  The linked registrations a refusal names, for the page drawn next.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private LinkedCancels $linked,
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
        $backTo = $this->urls->route('admin.events.show', ['eventId' => $eventId, ...ChangeCourse::listOf($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'cancelEventRegistration', self::form($eventRegistrationId), $backTo);
        }
        $reason = trim(FormInput::text($request, 'reason'));
        $withLinked = FormInput::ticked($request, LinkedCancels::FIELD);
        $named = [];
        if ($withLinked) {
            $read = $this->api->readEventRegistration($eventRegistrationId);
            $named = $read instanceof Registration ? OnItsWayWords::named($read->linked) : [];
        }
        $canceled = $this->api->cancelEventRegistration($eventRegistrationId, new CancelEventRegistrationRequest($reason === '' ? Omitted::Field : $reason, $withLinked ? true : Omitted::Field), $etag, FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($canceled instanceof Refusal) {
            $linked = $canceled->error->linked ?? [];
            if ($canceled->error->code === RefusalCode::CancelsLinked->value && $linked !== []) {
                $this->linked->remember($eventRegistrationId, $linked);

                return $this->outcome->showKept($backTo);
            }

            return $this->outcome->refused($request, $canceled, 'cancelEventRegistration', self::form($eventRegistrationId), $backTo);
        }
        $back = $canceled->givenBack;
        $words = $back !== null && $back->amount > 0 ? [MoneyAmount::shown($back->amount, $back->currency).' is refunded to the payment method used.'] : [];
        array_push($words, ...OnItsWayWords::canceledToo($named, $canceled, false));
        if ($words !== []) {
            $this->outcome->keep(self::REFUNDED, ['words' => implode(' ', $words)]);
        }

        return $this->outcome->done($request, $backTo, $back === null || $back->amount === 0 ? 'Registration canceled' : 'Registration refunded');
    }
}
