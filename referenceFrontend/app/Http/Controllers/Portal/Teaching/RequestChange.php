<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiClient;
use App\ApiClient\CalendarMeeting;
use App\ApiClient\EventChangeRequestType;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\ApiClient\RequestEventChangeRequest;
use App\ApiClient\RequestEventChangeRequestMeetings;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/teaching/{eventId}/changeRequests`: Send request, from Ask to move ({@see ShowAskToMove})
 * or Ask to cancel ({@see ShowAskToCancel}) (`requestEventChange`, docs/design.md EVT-11). The form says
 * which in its field `type`. A move sends every meeting as typed, each date and time read in the
 * organization's time zone and each keeping its meeting's id, where any of them differs from what stands,
 * and the area chosen where it differs from the present one; where neither differs it sends the meetings
 * as they stand, which the server refuses in its own words. A meeting whose form shows its end and asks
 * none, where the course states its length, is sent without one, and the server works it out. A cancel
 * sends the reason alone. Once sent
 * the person lands on the class's card, which says "Request sent" once. A refusal goes back to the form in
 * the server's words, at its field, what was typed kept; a second factor not live leads to giving it
 * again and then sends the form. The form carries the key its page drew, so a second press asks once
 * (API-4).
 */
final readonly class RequestChange
{
    /** The name of the form Ask to move. */
    public const string MOVE_FORM = 'askToMove';

    /** The name of the form Ask to cancel. */
    public const string CANCEL_FORM = 'askToCancel';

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
        $body = $move ? $this->move($request, $eventId) : self::cancel($request);
        if ($body instanceof Refusal) {
            return $this->outcome->refused($request, $body, 'requestEventChange', $form, $backTo);
        }
        $asked = $this->api->requestEventChange($eventId, $body, FormInput::text($request, IdempotencyKeys::FIELD));
        if ($asked instanceof Refusal) {
            return $this->outcome->refused($request, $asked, 'requestEventChange', $form, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('portal.teaching.class', ['eventId' => $eventId]), 'Request sent');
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
     * What Ask to move asks the server, or the fields it cannot send yet, each marked.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $eventId  The class, read for what stands now.
     */
    private function move(Request $request, string $eventId): RequestEventChangeRequest|Refusal
    {
        $event = $this->api->readEvent($eventId);
        if ($event instanceof Refusal) {
            return $event;
        }
        $faults = [];
        $meetings = [];
        $changed = false;
        $standing = [];
        foreach ($event->meetings as $meeting) {
            $standing[$meeting->id] = $meeting;
        }
        $rows = $request->input('meetings');
        foreach (is_array($rows) ? array_values($rows) : [] as $index => $row) {
            if (! is_array($row)) {
                continue;
            }
            $read = $this->meeting($row, 'meetings.'.$index, $faults);
            if ($read === null) {
                continue;
            }
            $id = self::cell($row, 'id');
            $meetings[] = new RequestEventChangeRequestMeetings($read[0], $read[1] ?? Omitted::Field, $id === '' ? Omitted::Field : $id);
            $changed = $changed || self::moved($standing[$id] ?? null, $read[0], $read[1]);
        }
        $reason = FormInput::text($request, 'reason');
        if ($reason === '') {
            $faults['reason'] = 'Give the reason.';
        }
        if ($faults !== []) {
            return self::malformed($faults);
        }
        $areaId = FormInput::text($request, 'areaId');
        $areaChanged = $areaId !== '' && $areaId !== ShowAskToMove::areaOf($event);
        $sendMeetings = $changed || count($meetings) !== count($event->meetings) || ! $areaChanged;

        return new RequestEventChangeRequest(
            EventChangeRequestType::Move,
            $reason,
            $sendMeetings ? $meetings : Omitted::Field,
            $areaChanged ? $areaId : Omitted::Field,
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
     * Whether a meeting typed differs from the one it moves.
     *
     * @param  ?CalendarMeeting  $standing  The meeting as it stands; null for one the class does not have.
     * @param  \DateTimeImmutable  $starts  The start typed.
     * @param  ?\DateTimeImmutable  $ends  The end typed; null where the form asks none.
     */
    private static function moved(?CalendarMeeting $standing, \DateTimeImmutable $starts, ?\DateTimeImmutable $ends): bool
    {
        return $standing === null || $standing->startsAt->getTimestamp() !== $starts->getTimestamp() || ($ends !== null && $standing->endsAt->getTimestamp() !== $ends->getTimestamp());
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
        return new Refusal(new RefusalError(RefusalCode::Malformed->value, 'Some of what was sent is not right.', 'The frontend did not send the form: a field is empty or not a date or a time.', $faults, null, null, null, null, null, null, null, null));
    }
}
