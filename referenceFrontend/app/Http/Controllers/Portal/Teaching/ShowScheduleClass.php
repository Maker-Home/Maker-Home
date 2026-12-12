<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\ApiClient\SchedulableCourse;
use App\Services\Admin\OrganizationTime;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\PortalResponses;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/teaching/schedule`: the form an instructor schedules a class of a course they teach with,
 * on the member's side (docs/design.md EVT-11, POR-12, EVT-25), from what `readClassScheduling` answers.
 * Course, a choice among the courses the person teaches; Date; Start time; End time, drawn where the course
 * chosen states no length, and otherwise the end worked out from its length and shown; Area, a choice
 * among the areas; and Schedule ({@see ScheduleClass}). One meeting: a class of several is made by an
 * admin. The course chosen is the one the last sending of the form chose, or the one the address names,
 * or the first.
 *
 * A double booking comes back as the admin's forms show it: the server's words as a warning at the area
 * and the time, what was typed kept, and Schedule anyway beside Schedule. Every other refusal comes back
 * in the server's words, at its field. While the person's second factor is not live the server refuses
 * Schedule, and the refusal leads them to give it again and sends the form once it is given.
 */
final readonly class ShowScheduleClass
{
    /** The page's title. */
    public const string TITLE = 'Schedule a class';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Who is signed in.
     * @param  PortalResponses  $responses  The page when what it needs cannot be read.
     * @param  OrganizationTime  $organization  The time zone the end worked out is shown in.
     * @param  IdempotencyKeys  $keys  The key the form carries, so a second press makes no second class.
     * @param  UrlGenerator  $urls  Where the form goes, and the way back.
     * @param  Session  $session  What the last sending of the form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private PortalResponses $responses,
        private OrganizationTime $organization,
        private IdempotencyKeys $keys,
        private UrlGenerator $urls,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     */
    public function __invoke(Request $request): Response
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->responses->refusedPage($token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::TITLE);
        }
        $options = $this->api->readClassScheduling($token->person->id);
        if ($options instanceof Refusal) {
            return $this->responses->refusedPage($options, 'readClassScheduling', self::TITLE);
        }
        $faults = FormFaults::fromSession($this->session);
        $refused = $faults->form === ScheduleClass::FORM;
        $wanted = $refused ? $request->old('courseId') : $request->query('courseId');
        $course = self::chosen($options->courses, is_string($wanted) ? $wanted : '');

        return new Response($this->views->make('portal.teaching.schedule', [
            'courses' => $options->courses,
            'areas' => $options->areas,
            'course' => $course,
            'ends' => $course?->lengthSeconds === null ? null : $this->endShown($course->lengthSeconds, $refused ? self::typed($request, 'date') : null, $refused ? self::typed($request, 'startTime') : null),
            'faults' => $faults,
            'form' => ScheduleClass::FORM,
            'action' => $this->urls->route('portal.teaching.schedule.send'),
            'back' => $this->urls->route('portal.classes'),
            'idempotencyKey' => $this->keys->forForm($request, ScheduleClass::FORM),
        ])->render());
    }

    /**
     * The course chosen: the one named, where the person teaches it, or else the first.
     *
     * @param  list<SchedulableCourse>  $courses  The courses the person teaches.
     * @param  string  $courseId  The course named; empty for none.
     */
    private static function chosen(array $courses, string $courseId): ?SchedulableCourse
    {
        foreach ($courses as $course) {
            if ($course->id === $courseId) {
                return $course;
            }
        }

        return $courses[0] ?? null;
    }

    /**
     * The end of a meeting of a course with a length, as the form shows it: the time it ends, where the
     * date and the start were typed, or else how long after the start.
     *
     * @param  int  $lengthSeconds  The course's length.
     * @param  ?string  $date  The date typed, `Y-m-d`; null for none.
     * @param  ?string  $start  The start typed, `H:i`; null for none.
     */
    private function endShown(int $lengthSeconds, ?string $date, ?string $start): string
    {
        $zone = $this->organization->zone();
        $starts = $date !== null && $start !== null ? \DateTimeImmutable::createFromFormat('!Y-m-d H:i', $date.' '.$start, $zone) : false;
        if ($starts instanceof \DateTimeImmutable) {
            return $starts->modify('+'.$lengthSeconds.' seconds')->format('g:i a');
        }

        return self::length($lengthSeconds).' after the start';
    }

    /**
     * What the last sending of the form typed in a field; null for nothing.
     *
     * @param  Request  $request  The request, with what the last sending left.
     * @param  string  $field  The field.
     */
    private static function typed(Request $request, string $field): ?string
    {
        $typed = $request->old($field);

        return is_string($typed) && $typed !== '' ? $typed : null;
    }

    /**
     * A length in hours and minutes, as a person reads it.
     *
     * @param  int  $seconds  The length.
     */
    private static function length(int $seconds): string
    {
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $parts = [];
        if ($hours > 0) {
            $parts[] = $hours.($hours === 1 ? ' hour' : ' hours');
        }
        if ($minutes > 0 || $parts === []) {
            $parts[] = $minutes.($minutes === 1 ? ' minute' : ' minutes');
        }

        return implode(' ', $parts);
    }
}
