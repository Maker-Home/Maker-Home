<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeEventCheckInRequest;
use App\ApiClient\CheckInRegistrationRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\SetRegistrationCompletionRequest;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Events\RosterLine;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The marks of a roster (docs/design.md POR-12, EVT-9, EVT-10, EVT-24, AGR-6), for any page that takes
 * attendance: each press calls its one operation and goes back to the page it names. A mark set goes back
 * with nothing to say, since the row shows it; a refusal goes back with the server's words, kept under the
 * form's name ({@see self::form()}), or with the dialog that confirms it is you where the second factor is
 * needed again ({@see FormOutcome}). Submitting attendance goes to the page given for it, with
 * {@see self::SUBMITTED}.
 */
final readonly class RosterActions
{
    /** What a page says once attendance is submitted. */
    public const string SUBMITTED = 'Attendance submitted';

    /** The name of the form that submits attendance, as its refusal names it. */
    public const string SUBMIT_FORM = 'submitAttendance';

    /** The form field that carries Late. */
    public const string LATE = 'late';

    /** The form field that carries Left early. */
    public const string LEFT_EARLY = 'leftEarly';

    /**
     * The form field that carries the certifications ticked as earned. The form always sends it once
     * empty, so a form with no box ticked still says that none was earned.
     */
    public const string CERTIFICATIONS = 'certificationIds';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Back to the page, with a refusal or the dialog.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
    ) {}

    /**
     * The name a row's form is refused under: its control and the registration, so the key it carries is
     * put back for that one form alone ({@see IdempotencyKeys}).
     *
     * @param  string  $control  The control: `checkIn`, `noShow` or `completion`.
     * @param  string  $registrationId  The registration.
     */
    public static function form(string $control, string $registrationId): string
    {
        return $control.'.'.$registrationId;
    }

    /**
     * The words of the box that confirms Submit attendance: how many are checked in, how many completed
     * and how many did not come, of the roster as it stands.
     *
     * @param  list<RosterLine>  $lines  The roster.
     */
    public static function counts(array $lines): string
    {
        $attended = count(array_filter($lines, static fn (RosterLine $line): bool => $line->attended));
        $completed = count(array_filter($lines, static fn (RosterLine $line): bool => $line->completed));

        return $attended.' checked in, '.$completed.' completed, '.(count($lines) - $attended).' did not come.';
    }

    /**
     * Check a person in at a meeting (`checkInRegistration`), with the form's idempotency key.
     *
     * @param  Request  $request  The form.
     * @param  string  $eventId  The event.
     * @param  string  $meetingId  The meeting.
     * @param  string  $registrationId  The registration.
     * @param  string  $backTo  The page's address.
     */
    public function checkIn(Request $request, string $eventId, string $meetingId, string $registrationId, string $backTo): RedirectResponse
    {
        $answer = $this->api->checkInRegistration($eventId, new CheckInRegistrationRequest(meetingId: $meetingId, eventRegistrationId: $registrationId), FormInput::filled($request, IdempotencyKeys::FIELD));

        return $this->after($request, $answer, 'checkInRegistration', self::form('checkIn', $registrationId), $backTo);
    }

    /**
     * Set or clear Late or Left early on a check-in (`changeEventCheckIn`): the field the form sends, `1`
     * to set it and `0` to clear it. A field with any other value is not sent.
     *
     * @param  Request  $request  The form.
     * @param  string  $checkInId  The check-in.
     * @param  string  $registrationId  Its registration, which names the form.
     * @param  string  $backTo  The page's address.
     */
    public function changeCheckIn(Request $request, string $checkInId, string $registrationId, string $backTo): RedirectResponse
    {
        $answer = $this->api->changeEventCheckIn($checkInId, new ChangeEventCheckInRequest(self::mark($request, self::LATE), self::mark($request, self::LEFT_EARLY)));

        return $this->after($request, $answer, 'changeEventCheckIn', self::form('checkIn', $registrationId), $backTo);
    }

    /**
     * Undo a check-in (`removeEventCheckIn`).
     *
     * @param  Request  $request  The form.
     * @param  string  $checkInId  The check-in.
     * @param  string  $registrationId  Its registration, which names the form.
     * @param  string  $backTo  The page's address.
     */
    public function removeCheckIn(Request $request, string $checkInId, string $registrationId, string $backTo): RedirectResponse
    {
        return $this->after($request, $this->api->removeEventCheckIn($checkInId), 'removeEventCheckIn', self::form('checkIn', $registrationId), $backTo);
    }

    /**
     * Mark a person a no-show at a meeting (`markRegistrationNoShow`).
     *
     * @param  Request  $request  The form.
     * @param  string  $registrationId  The registration.
     * @param  string  $meetingId  The meeting.
     * @param  string  $backTo  The page's address.
     */
    public function markNoShow(Request $request, string $registrationId, string $meetingId, string $backTo): RedirectResponse
    {
        return $this->after($request, $this->api->markRegistrationNoShow($registrationId, $meetingId), 'markRegistrationNoShow', self::form('noShow', $registrationId), $backTo);
    }

    /**
     * Undo a no-show at a meeting (`clearRegistrationNoShow`).
     *
     * @param  Request  $request  The form.
     * @param  string  $registrationId  The registration.
     * @param  string  $meetingId  The meeting.
     * @param  string  $backTo  The page's address.
     */
    public function clearNoShow(Request $request, string $registrationId, string $meetingId, string $backTo): RedirectResponse
    {
        return $this->after($request, $this->api->clearRegistrationNoShow($registrationId, $meetingId), 'clearRegistrationNoShow', self::form('noShow', $registrationId), $backTo);
    }

    /**
     * Mark a person completed (`setRegistrationCompletion`). Sent from the form that names which
     * certifications they earned ({@see self::CERTIFICATIONS}), it sends the ones ticked; sent from the
     * row's own button, it sends none, so they earn every certification the class's course grants. A
     * refusal goes back to the form where it was sent from one.
     *
     * @param  Request  $request  The form.
     * @param  string  $registrationId  The registration.
     * @param  string  $backTo  The page's address.
     * @param  ?string  $formAt  The address of the form that names the certifications; null for none.
     */
    public function complete(Request $request, string $registrationId, string $backTo, ?string $formAt = null): RedirectResponse
    {
        $chosen = self::chosen($request);
        $answer = $this->api->setRegistrationCompletion($registrationId, new SetRegistrationCompletionRequest($chosen ?? Omitted::Field));

        if ($answer instanceof Refusal && $chosen !== null && $formAt !== null) {
            return $this->outcome->refused($request, $answer, 'setRegistrationCompletion', self::form('completion', $registrationId), $formAt);
        }

        return $this->after($request, $answer, 'setRegistrationCompletion', self::form('completion', $registrationId), $backTo);
    }

    /**
     * Undo Completed (`clearRegistrationCompletion`).
     *
     * @param  Request  $request  The form.
     * @param  string  $registrationId  The registration.
     * @param  string  $backTo  The page's address.
     */
    public function clearCompletion(Request $request, string $registrationId, string $backTo): RedirectResponse
    {
        return $this->after($request, $this->api->clearRegistrationCompletion($registrationId), 'clearRegistrationCompletion', self::form('completion', $registrationId), $backTo);
    }

    /**
     * Submit the event's attendance (`submitEventAttendance`), with the form's idempotency key: once
     * done, to the page given for it, which says so; a refusal goes back to the roster.
     *
     * @param  Request  $request  The form.
     * @param  string  $eventId  The event.
     * @param  string  $backTo  The roster's address.
     * @param  string  $doneTo  Where the browser goes once it is submitted.
     */
    public function submit(Request $request, string $eventId, string $backTo, string $doneTo): RedirectResponse
    {
        $answer = $this->api->submitEventAttendance($eventId, FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($answer instanceof Refusal) {
            return $this->outcome->refused($request, $answer, 'submitEventAttendance', self::SUBMIT_FORM, $backTo);
        }

        return $this->outcome->done($request, $doneTo, self::SUBMITTED);
    }

    /**
     * Back to the page: with the refusal where there is one.
     *
     * @param  Request  $request  The form.
     * @param  object|true  $answer  The operation's answer: a refusal, or what it did.
     * @param  string  $operation  The operation, for the log.
     * @param  string  $form  The form's name.
     * @param  string  $backTo  The page's address.
     */
    private function after(Request $request, object|true $answer, string $operation, string $form, string $backTo): RedirectResponse
    {
        if ($answer instanceof Refusal) {
            return $this->outcome->refused($request, $answer, $operation, $form, $backTo);
        }

        return new RedirectResponse($backTo, 303);
    }

    /**
     * The certifications ticked as earned, where the form that names them sent this.
     *
     * @param  Request  $request  The form.
     * @return ?list<string> Null where no such form was sent.
     */
    private static function chosen(Request $request): ?array
    {
        if (! array_key_exists(self::CERTIFICATIONS, $request->request->all())) {
            return null;
        }

        return array_values(array_filter(FormInput::values($request, self::CERTIFICATIONS), static fn (string $id): bool => $id !== ''));
    }

    /**
     * A mark as the form sends it: `1` sets it, `0` clears it, and anything else leaves it out.
     *
     * @param  Request  $request  The form.
     * @param  string  $field  The field.
     */
    private static function mark(Request $request, string $field): bool|Omitted
    {
        return match (FormInput::sent($request, $field)) {
            '1' => true,
            '0' => false,
            default => Omitted::Field,
        };
    }
}
