<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiClient;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\ApiClient\RequestSessionChangeRequest;
use App\ApiClient\RequestSessionChangeRequestAreas;
use App\ApiClient\SessionChangeRequestType;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Sessions\AreaRows;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/teaching/{sessionId}/change-requests`: Send request, from Ask to move ({@see ShowAskToMove})
 * or Ask to cancel ({@see ShowAskToCancel}) (`requestSessionChange`, docs/design.md EVT-11). The form says
 * which in its field `type`. A move sends the class's start and end as typed, the date and times read in
 * the organization's time zone, and its areas and the part each is held for (EVT-25), where the form drew them; where nothing
 * differs from what stands the server refuses it in its own words. Where the form shows the end and asks
 * none, as where the program states its length, none is sent, and the server works it out. A cancel
 * sends the reason alone. Move anyway sends the move with the double booking allowed.
 *
 * Where it lands follows the server's answer, never what the form's words said, since somebody may have
 * signed up between the page and the press. A change made at once (`automatic`): a move lands on the
 * class's card, which says "Class moved" once; a cancel lands on the Teaching page, since the person no longer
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

    /** What the card says once a request is sent to an admin, or where the form said Move or Cancel class and the request went to one. */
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
     * @param  string  $sessionId  The class.
     */
    public function __invoke(Request $request, string $sessionId): RedirectResponse
    {
        $move = FormInput::text($request, 'type') !== SessionChangeRequestType::Cancel->value;
        $form = $move ? self::MOVE_FORM : self::CANCEL_FORM;
        $backTo = $this->urls->route($move ? 'portal.teaching.changeRequests.move' : 'portal.teaching.changeRequests.cancel', ['sessionId' => $sessionId]);
        $body = $move ? $this->move($request) : self::cancel($request);
        if ($body instanceof Refusal) {
            return $this->outcome->refused($request, $body, 'requestSessionChange', $form, $backTo);
        }
        $asked = $this->api->requestSessionChange($sessionId, $body, FormInput::text($request, IdempotencyKeys::FIELD));
        if ($asked instanceof Refusal) {
            return $this->outcome->refused($request, $asked, 'requestSessionChange', $form, $backTo);
        }

        $card = $this->urls->route('portal.teaching.session', ['sessionId' => $sessionId]);
        if ($asked->automatic) {
            return $move
                ? $this->outcome->done($request, $card, 'Class moved')
                : $this->outcome->done($request, $this->urls->route('portal.teaching'), 'Class canceled');
        }

        return $this->outcome->done($request, $card, self::SENT);
    }

    /**
     * What Ask to cancel asks the server: the reason.
     *
     * @param  Request  $request  The form's request.
     */
    private static function cancel(Request $request): RequestSessionChangeRequest|Refusal
    {
        $reason = FormInput::text($request, 'reason');
        if ($reason === '') {
            return self::invalidArgument(['reason' => 'Give the reason.']);
        }

        return new RequestSessionChangeRequest(SessionChangeRequestType::Cancel, $reason);
    }

    /**
     * What Ask to move asks the server, the double booking allowed where Move anyway was pressed, or the
     * fields it cannot send yet, each marked.
     *
     * @param  Request  $request  The form's request.
     */
    private function move(Request $request): RequestSessionChangeRequest|Refusal
    {
        $faults = [];
        $fields = $request->all();
        $read = $this->times($fields, $faults);
        $areas = AreaRows::read($request->input('areas'), 'areas', $this->time, static fn (string $areaId, \DateTimeImmutable|Omitted $startsAt, \DateTimeImmutable|Omitted $endsAt): RequestSessionChangeRequestAreas => new RequestSessionChangeRequestAreas($areaId, $startsAt, $endsAt), $faults);
        if ($areas instanceof ShownRefusal) {
            $faults = [...$faults, ...$areas->fields];
        }
        $reason = FormInput::text($request, 'reason');
        if ($reason === '') {
            $faults['reason'] = 'Give the reason.';
        }
        if ($faults !== [] || $read === null || $areas instanceof ShownRefusal) {
            return self::invalidArgument($faults);
        }

        return new RequestSessionChangeRequest(
            SessionChangeRequestType::Move,
            $reason,
            $read[0],
            $read[1] ?? Omitted::Field,
            // A form that drew no areas, where none could be offered, leaves them as they stand.
            $request->has('areas') ? $areas : Omitted::Field,
            FormInput::text($request, self::DOUBLE_BOOKING) === '1' ? true : Omitted::Field,
        );
    }

    /**
     * The class's start and end as typed, read in the organization's time zone; no end where the form asks
     * none, as where it shows the end its program's length gives.
     *
     * @param  array<array-key, mixed>  $row  The form's fields.
     * @param  array<string, string>  $faults  The fields at fault so far, added to.
     * @return ?array{0: \DateTimeImmutable, 1: ?\DateTimeImmutable} Null where a time is at fault.
     */
    private function times(array $row, array &$faults): ?array
    {
        $date = self::cell($row, 'date');
        $start = self::cell($row, 'startTime');
        $asksEnd = array_key_exists('endTime', $row);
        $end = self::cell($row, 'endTime');
        if ($date === '' || $start === '') {
            $faults['startsAt'] = 'Give the date and the start time.';
        }
        if ($asksEnd && $end === '') {
            $faults['endsAt'] = 'Give the end time.';
        }
        if ($date === '' || $start === '' || ($asksEnd && $end === '')) {
            return null;
        }
        $starts = $this->time->fromField($date.'T'.$start, 'startsAt');
        $ends = $asksEnd ? $this->time->fromField($date.'T'.$end, 'endsAt') : null;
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
     * One field of the form, as text.
     *
     * @param  array<array-key, mixed>  $row  The form's fields.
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
    private static function invalidArgument(array $faults): Refusal
    {
        return new Refusal(new RefusalError(RefusalCode::InvalidArgument->value, 'Some fields aren\'t valid. Check them and try again.', 'The frontend did not send the form: a field is empty or not a date or a time.', $faults, null, null, null, null, null, null, null, null, null, null, null, null));
    }
}
