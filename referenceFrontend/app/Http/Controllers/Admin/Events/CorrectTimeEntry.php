<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\CorrectTimeEntryRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/events/{eventId}/attendance/meetings/{meetingId}/timeEntries/{personId}`: correct when an
 * instructor started and stopped one meeting of a class (docs/design.md INS-2, `correctTimeEntry`), and
 * go back to the class's attendance page at that meeting, which says so once. Each time is read where
 * the organization is; one left empty is sent as not recorded. The form sends beside each field the
 * moment it showed, so a time sent back unchanged keeps its seconds and, in the hour the clocks repeat,
 * its moment ({@see OrganizationTime::fromFieldKeeping()}). The correction asks a recent reauthentication:
 * where the API asks for one, the person confirms it is them and the form is sent again. A refusal goes
 * back to the form, in the server's words, by its field. It goes with the version tag of the entry's row as
 * the form drew it ({@see RecordTags}).
 */
final readonly class CorrectTimeEntry
{
    /** The form's name on its page. */
    public const string FORM = 'correctTimeEntry';

    /** The field beside each time that holds the moment the form showed. */
    public const string SHOWN = 'Shown';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Back to the form, on to the attendance page, or on to the dialog that confirms it is you.
     * @param  AdminFeedback  $feedback  Where a refusal found before the API is asked is kept for the form.
     * @param  OrganizationTime  $time  Reads the times typed.
     * @param  UrlGenerator  $urls  The attendance page and the form's.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
        private OrganizationTime $time,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send the correction.
     *
     * @param  Request  $request  The form, with `startedAt`, `stoppedAt` and `reason`.
     * @param  string  $eventId  The class, from the path.
     * @param  string  $meetingId  The meeting, from the path.
     * @param  string  $personId  The instructor, from the path.
     */
    public function __invoke(Request $request, string $eventId, string $meetingId, string $personId): RedirectResponse
    {
        $at = ['eventId' => $eventId, 'meetingId' => $meetingId, 'personId' => $personId];
        $backTo = $this->urls->route('admin.events.attendance.timeEntry', $at);
        $started = $this->typed($request, 'startedAt');
        $stopped = $this->typed($request, 'stoppedAt');
        if ($started instanceof ShownRefusal || $stopped instanceof ShownRefusal) {
            $this->feedback->refused($started instanceof ShownRefusal ? $started : $stopped, self::FORM);
            $request->flashExcept(['_token']);

            return new RedirectResponse($backTo, 303);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'correctTimeEntry', self::FORM, $backTo);
        }
        $corrected = $this->api->correctTimeEntry($meetingId, $personId, new CorrectTimeEntryRequest($started, $stopped, FormInput::text($request, 'reason')), $etag);
        if ($corrected instanceof Refusal) {
            return $this->outcome->refused($request, $corrected, 'correctTimeEntry', self::FORM, $backTo, ['meetingId' => $meetingId, 'personId' => $personId]);
        }

        return $this->outcome->done($request, $this->urls->route('admin.events.attendance.meeting', ['eventId' => $eventId, 'meetingId' => $meetingId]), 'Class time corrected.');
    }

    /**
     * One time as typed, read in the organization's time zone.
     *
     * @param  Request  $request  The form.
     * @param  string  $field  The field, as the operation names it.
     * @return \DateTimeImmutable|ShownRefusal|null Null for a field left empty: not recorded.
     */
    private function typed(Request $request, string $field): \DateTimeImmutable|ShownRefusal|null
    {
        return $this->time->fromFieldKeeping(FormInput::text($request, $field), $field, FormInput::text($request, $field.self::SHOWN));
    }
}
