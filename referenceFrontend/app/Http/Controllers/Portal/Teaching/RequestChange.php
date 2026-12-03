<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiClient;
use App\ApiClient\EventChangeRequestType;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\ApiClient\RequestEventChangeRequest;
use App\ApiClient\RequestEventChangeRequestMeetings;
use App\ApiClient\RequestEventChangeRequestMeetingsAreas;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\Events\MeetingAreaRows;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/teaching/{eventId}/changeRequests`: Send request, from Ask to move ({@see ShowAskToMove})
 * or Ask to cancel ({@see ShowAskToCancel}) (`requestEventChange`, docs/design.md EVT-11). The form says
 * which in its field `type`. A move sends every meeting whole, as typed, each date and time read in the
 * organization's time zone, each keeping its meeting's id, and each with its areas and the part each is
 * held for (EVT-25); where nothing differs from what stands the server refuses it in its own words. A meeting whose form shows its end and asks
 * none, where the course states its length, is sent without one, and the server works it out. A cancel
 * sends the reason alone. Move anyway sends the move with the double booking allowed.
 *
 * Where it lands follows the server's answer, never what the form's words said, since somebody may have
 * signed up between the page and the press. A change made at once (`automatic`): a move lands on the
 * class's card, which says "Class moved" once; a cancel lands on Classes, since the person no longer
 * teaches the class, which says "Class canceled" once. A request that waits for an admin lands on the
 * card, which says "Request sent" once, or, where the form was drawn as one that changes the class at
 * once (its field `mayMoveOrCancel`), that somebody has signed up so the request went to an admin. A
 * refusal goes back to the form in the server's words, at its field, what was typed kept, a double
 * booking among them; a second factor not live leads to giving it again and then sends the form. The
 * form carries the key its page drew, so a second press asks once (API-4).
 */
final readonly class RequestChange
{
    /** The name of the form Ask to move. */
    public const string MOVE_FORM = 'askToMove';

    /** The name of the form Ask to cancel. */
    public const string CANCEL_FORM = 'askToCancel';

    /** The field a form drawn as one that changes the class at once carries. */
    public const string AT_ONCE = 'mayMoveOrCancel';

    /** The field Move anyway sends, which allows a double booking. */
    public const string DOUBLE_BOOKING = 'allowDoubleBooking';

    /** What the card says where the form said Move or Cancel class and the request went to an admin. */
    public const string SENT_TO_ADMIN = 'Someone has signed up, so your request was sent to an admin.';

    /** What the card says once a request is sent to an admin. */
    public const string SENT = 'Request sent';

    /**
     * @param  ApiClient  $api  The API.
     * @param  OrganizationTime  $time  Reads the dates and the times typed.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The forms' pages and the class's card.
     */
    public function __construct(
        private ApiClient $api,
        private OrganizationTime $time,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $eventId  The class.
     */
    public function __invoke(Request $request, string $eventId): RedirectResponse
    {
        $move = FormInput::text($request, 'type') !== EventChangeRequestType::Cancel->value;
        $form = $move ? self::MOVE_FORM : self::CANCEL_FORM;
        $backTo = $this->urls->route($move ? 'portal.teaching.changeRequests.move' : 'portal.teaching.changeRequests.cancel', ['eventId' => $eventId]);
        $body = $move ? $this->move($request) : self::cancel($request);
        if ($body instanceof Refusal) {
            return $this->outcome->refused($request, $body, 'requestEventChange', $form, $backTo);
        }
        $asked = $this->api->requestEventChange($eventId, $body, FormInput::text($request, IdempotencyKeys::FIELD));
        if ($asked instanceof Refusal) {
            return $this->outcome->refused($request, $asked, 'requestEventChange', $form, $backTo);
        }

        $card = $this->urls->route('portal.teaching.class', ['eventId' => $eventId]);
        if ($asked->automatic) {
            return $move
                ? $this->outcome->done($request, $card, 'Class moved')
                : $this->outcome->done($request, $this->urls->route('portal.classes'), 'Class canceled');
        }

        return $this->outcome->done($request, $card, FormInput::text($request, self::AT_ONCE) === '1' ? self::SENT_TO_ADMIN : self::SENT);
    }

    /**
     * What Ask to cancel asks the server: the reason.
     *
     * @param  Request  $request  The form's request.
     */
    private static function cancel(Request $request): RequestEventChangeRequest|Refusal
    {
        $reason = FormInput::text($request, 'reason');
        if ($reason === '') {
            return self::malformed(['reason' => 'Give the reason.']);
        }

        return new RequestEventChangeRequest(EventChangeRequestType::Cancel, $reason);
    }

    /**
     * What Ask to move asks the server, the double booking allowed where Move anyway was pressed, or the
     * fields it cannot send yet, each marked.
     *
     * @param  Request  $request  The form's request.
     */
    private function move(Request $request): RequestEventChangeRequest|Refusal
    {
        $faults = [];
        $meetings = [];
        $rows = $request->input('meetings');
        foreach (is_array($rows) ? array_values($rows) : [] as $index => $row) {
            if (! is_array($row)) {
                continue;
            }
            $read = $this->meeting($row, 'meetings.'.$index, $faults);
            $areas = MeetingAreaRows::read($row['areas'] ?? null, 'meetings.'.$index.'.areas', $this->time, static fn (string $areaId, \DateTimeImmutable|Omitted $startsAt, \DateTimeImmutable|Omitted $endsAt): RequestEventChangeRequestMeetingsAreas => new RequestEventChangeRequestMeetingsAreas($areaId, $startsAt, $endsAt), $faults);
            if ($areas instanceof ShownRefusal) {
                $faults = [...$faults, ...$areas->fields];
            }
            if ($read === null || $areas instanceof ShownRefusal) {
                continue;
            }
            $id = self::cell($row, 'id');
            $meetings[] = new RequestEventChangeRequestMeetings($read[0], $read[1] ?? Omitted::Field, $areas, $id === '' ? Omitted::Field : $id);
        }
        $reason = FormInput::text($request, 'reason');
        if ($reason === '') {
            $faults['reason'] = 'Give the reason.';
        }
        if ($faults !== []) {
            return self::malformed($faults);
        }

        return new RequestEventChangeRequest(
            EventChangeRequestType::Move,
            $reason,
            $meetings,
            FormInput::text($request, self::DOUBLE_BOOKING) === '1' ? true : Omitted::Field,
        );
    }

    /**
     * One meeting as typed: its start and its end, read in the organization's time zone; no end where the
     * form asks none, as where it shows the end its course's length gives.
     *
     * @param  array<array-key, mixed>  $row  The row's fields.
     * @param  string  $field  The meeting's field, as the operation names it (`meetings.0`).
     * @param  array<string, string>  $faults  The fields at fault so far, added to.
     * @return ?array{0: \DateTimeImmutable, 1: ?\DateTimeImmutable} Null where the row is at fault.
     */
    private function meeting(array $row, string $field, array &$faults): ?array
    {
        $date = self::cell($row, 'date');
        $start = self::cell($row, 'startTime');
        $asksEnd = array_key_exists('endTime', $row);
        $end = self::cell($row, 'endTime');
        if ($date === '' || $start === '') {
            $faults[$field.'.startsAt'] = 'Give the date and the start time.';
        }
        if ($asksEnd && $end === '') {
            $faults[$field.'.endsAt'] = 'Give the end time.';
        }
        if ($date === '' || $start === '' || ($asksEnd && $end === '')) {
            return null;
        }
        $starts = $this->time->fromField($date.'T'.$start, $field.'.startsAt');
        $ends = $asksEnd ? $this->time->fromField($date.'T'.$end, $field.'.endsAt') : null;
        foreach ([$starts, $ends] as $read) {
            if ($read instanceof ShownRefusal) {
                $faults = [...$faults, ...$read->fields];
            }
        }
        if (! $starts instanceof \DateTimeImmutable || $ends instanceof ShownRefusal) {
            return null;
        }

        return [$starts, $ends];
    }

    /**
     * One field of a row, as text.
     *
     * @param  array<array-key, mixed>  $row  The row's fields.
     * @param  string  $name  The field.
     */
    private static function cell(array $row, string $name): string
    {
        $value = $row[$name] ?? null;

        return is_string($value) ? trim($value) : '';
    }

    /**
     * The fields the form cannot send yet, as the server would refuse them.
     *
     * @param  array<string, string>  $faults  What is wrong with each field.
     */
    private static function malformed(array $faults): Refusal
    {
        return new Refusal(new RefusalError(RefusalCode::Malformed->value, 'Some fields aren\'t valid. Check them and try again.', 'The frontend did not send the form: a field is empty or not a date or a time.', $faults, null, null, null, null, null, null, null, null, null, null, null, null));
    }
}
