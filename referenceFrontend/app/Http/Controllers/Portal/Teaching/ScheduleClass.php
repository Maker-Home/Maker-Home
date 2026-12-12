<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\ApiClient\SchedulableCourse;
use App\ApiClient\ScheduleClassRequest;
use App\ApiClient\ScheduleClassRequestMeetings;
use App\ApiClient\ScheduleClassRequestMeetingsAreas;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\Events\MeetingAreaRows;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/teaching/schedule`: schedule a class of a course one teaches (`scheduleClass`,
 * docs/design.md EVT-11, POR-12, EVT-25), from the form {@see ShowScheduleClass} draws: one meeting, on the
 * date at the start typed, read in the organization's time zone, with the end typed where the course
 * states no length, in the areas chosen, each with the part it is held for (EVT-25). Schedule anyway sends the same with the double booking allowed.
 * The class is published at once, and the person lands on its roster, which says "Class scheduled" once.
 * A refusal goes back to the form in the server's words, what was typed kept; a second factor not live
 * leads to giving it again and then sends the form. The form carries the key its page drew, so a second
 * press makes no second class (API-4).
 */
final readonly class ScheduleClass
{
    /** The form's name on its page. */
    public const string FORM = 'scheduleClass';

    /** The field Schedule anyway sends, which allows a double booking. */
    public const string DOUBLE_BOOKING = 'allowDoubleBooking';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Who schedules it.
     * @param  OrganizationTime  $time  Reads the date and the times typed.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The form's page and the class's roster.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private OrganizationTime $time,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $backTo = $this->urls->route('portal.teaching.schedule');
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::FORM, $backTo);
        }
        $options = $this->api->readClassScheduling($token->person->id);
        if ($options instanceof Refusal) {
            return $this->outcome->refused($request, $options, 'readClassScheduling', self::FORM, $backTo);
        }
        $course = self::course($options->courses, FormInput::text($request, 'courseId'));
        $body = $this->body($request, $course);
        if ($body instanceof Refusal) {
            return $this->outcome->refused($request, $body, 'scheduleClass', self::FORM, $backTo);
        }
        $made = $this->api->scheduleClass($course->id ?? '', $body, FormInput::text($request, IdempotencyKeys::FIELD));
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'scheduleClass', self::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('portal.teaching.class', ['eventId' => $made->id]), 'Class scheduled');
    }

    /**
     * The course chosen, where the person teaches it; null where they do not.
     *
     * @param  list<SchedulableCourse>  $courses  The courses the person teaches.
     * @param  string  $courseId  The course chosen.
     */
    private static function course(array $courses, string $courseId): ?SchedulableCourse
    {
        foreach ($courses as $course) {
            if ($course->id === $courseId) {
                return $course;
            }
        }

        return null;
    }

    /**
     * What the form asks the server, or the fields it cannot send yet, each marked.
     *
     * @param  Request  $request  The form's request.
     * @param  ?SchedulableCourse  $course  The course chosen; null where none the person teaches was.
     */
    private function body(Request $request, ?SchedulableCourse $course): ScheduleClassRequest|Refusal
    {
        $faults = [];
        if ($course === null) {
            $faults['courseId'] = 'Choose a course.';
        }
        $date = FormInput::text($request, 'date');
        if ($date === '') {
            $faults['date'] = 'Give the date.';
        }
        $startTime = FormInput::text($request, 'startTime');
        if ($startTime === '') {
            $faults['meetings.0.startsAt'] = 'Give the start time.';
        }
        $endTime = FormInput::text($request, 'endTime');
        $withEnd = $course !== null && $course->lengthSeconds === null;
        if ($withEnd && $endTime === '') {
            $faults['meetings.0.endsAt'] = 'Give the end time.';
        }
        $areas = MeetingAreaRows::read($request->input('meetings.0.areas'), 'meetings.0.areas', $this->time, static fn (string $areaId, \DateTimeImmutable|Omitted $startsAt, \DateTimeImmutable|Omitted $endsAt): ScheduleClassRequestMeetingsAreas => new ScheduleClassRequestMeetingsAreas($areaId, $startsAt, $endsAt), $faults);
        if ($areas instanceof ShownRefusal) {
            $faults = [...$faults, ...$areas->fields];
        } elseif ($areas === []) {
            $faults['meetings.0.areas'] = 'Choose an area.';
        }
        $starts = $date === '' || $startTime === '' ? null : $this->time->fromField($date.'T'.$startTime, 'meetings.0.startsAt');
        $ends = ! $withEnd || $date === '' || $endTime === '' ? null : $this->time->fromField($date.'T'.$endTime, 'meetings.0.endsAt');
        foreach ([$starts, $ends] as $read) {
            if ($read instanceof ShownRefusal) {
                $faults = [...$faults, ...$read->fields];
            }
        }
        if ($faults !== [] || ! $starts instanceof \DateTimeImmutable || $areas instanceof ShownRefusal) {
            return new Refusal(new RefusalError(RefusalCode::InvalidArgument->value, 'Some fields aren\'t valid. Check them and try again.', 'The frontend did not send the form: a field is empty or not a date or a time.', $faults, null, null, null, null, null, null, null, null, null, null, null, null));
        }

        return new ScheduleClassRequest(
            [new ScheduleClassRequestMeetings($starts, $ends instanceof \DateTimeImmutable ? $ends : Omitted::Field, $areas)],
            FormInput::text($request, self::DOUBLE_BOOKING) === '1' ? true : Omitted::Field,
        );
    }
}
