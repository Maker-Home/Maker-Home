<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Contracts\SettingsReader;
use App\Enums\ClassRequests\ClassRequestsFrom;
use App\Enums\ClassRequests\TimeOfDay;
use App\Enums\ClassRequests\Weekday;
use App\Enums\Events\EventAudience;
use App\Enums\Events\EventState;
use App\Models\ClassRequests\ClassRequest;
use App\Services\ClassRequests\ClassRequestReader;
use App\Services\ClassRequests\ClassRequests;
use App\Services\Courses\Courses;
use App\Services\Events\EventLists;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\ClassRequests\ClassRequestAsk;
use App\Support\ClassRequests\ClassRequestSettings;
use App\Support\Events\CalendarFilter;
use App\Support\Refusal;

/**
 * The chapter of class requests (docs/design.md EVT-17), made at the real now through the class requests
 * part, as each person would ask on the portal: for each course for everyone that is offered and has no
 * published class meeting on the day of loading or later, a few of the set's people ask for it, each with
 * days and times of their own, the first sample member who signs in asks for the first three of them, and
 * two of the people suggest a class that does not exist yet. Every request
 * passes the checks of asking, so none is for a course with a class coming. A load adds only what is
 * missing: the askers are taken in the set's own order, the registrants and then the people by roster
 * number, whether this load made them or found them, and a person who has asked already is not asked
 * again, so a second load adds nothing, at any hour of the day. Where the setting lets only members ask,
 * it makes none.
 */
final readonly class ClassRequestSamples implements SampleChapter
{
    /** The roster number of the sample member who asks for several courses, the first who signs in. */
    private const int KEEN = 0;

    /** How many courses that member asks for. */
    private const int KEEN_ASKS = 3;

    /** The classes the set's people suggest: a name, what it would teach. */
    private const array SUGGESTIONS = [
        ['Intro to Soldering', "Learn to solder through-hole parts and build a small blinking light kit to take home.\nIrons and kits would be provided."],
        ['Resin Casting Basics', 'Mixing, pouring and demolding two-part resin, with silicone molds made from your own parts.'],
    ];

    /**
     * @param  ClassRequests  $requests  Makes each request.
     * @param  ClassRequestReader  $reader  The requests there already.
     * @param  Courses  $courses  Each course's record.
     * @param  EventLists  $lists  The classes of a course from the day of loading on.
     * @param  SettingsReader  $settings  Who may ask.
     */
    public function __construct(
        private ClassRequests $requests,
        private ClassRequestReader $reader,
        private Courses $courses,
        private EventLists $lists,
        private SettingsReader $settings,
    ) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'classRequests';
    }

    /**
     * What it holds.
     */
    #[\Override]
    public function words(): string
    {
        return 'class requests and suggestions';
    }

    /**
     * Nothing is made at the start of the walk.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function start(SampleContext $context): int
    {
        return 0;
    }

    /**
     * Nothing is done through the walk.
     *
     * @param  SampleContext  $context  The load.
     * @return list<SampleAction>
     */
    #[\Override]
    public function actions(SampleContext $context): array
    {
        return [];
    }

    /**
     * Ask for the courses with no class coming, and make the suggestions, where they are not there yet.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        if ($this->settings->text(ClassRequestSettings::CLASS_REQUESTS_FROM) !== ClassRequestsFrom::Everyone->value) {
            return 0;
        }
        $byNumber = $context->people;
        ksort($byNumber);
        $people = [...$context->registrants, ...array_values($byNumber)];
        if ($people === []) {
            return 0;
        }
        $made = 0;
        $place = 0;
        $askable = [];
        foreach (array_values($context->courses) as $index => $details) {
            $course = $this->courses->record($details->id);
            if ($course === null || $course->retired_at !== null || $course->audience !== EventAudience::Everyone || $this->hasClassFromToday($context, $details->id)) {
                continue;
            }
            $askable[] = [$course, $details->id];
            for ($asker = 0; $asker < 2 + ($index % 4); $asker++) {
                $person = $people[$place++ % count($people)];
                if ($this->reader->openFor($person->id, $course->id) !== null) {
                    continue;
                }
                $asked = $this->requests->request($person, new ClassRequestAsk($details->id, null, null, self::days($place), self::times($place)), null);
                $made += $asked instanceof ClassRequest ? 1 : 0;
            }
        }
        $keen = $context->people[self::KEEN] ?? null;
        if ($keen !== null) {
            foreach (array_slice($askable, 0, self::KEEN_ASKS) as $number => [$course, $courseId]) {
                if ($this->reader->openFor($keen->id, $course->id) === null) {
                    $made += $this->requests->request($keen, new ClassRequestAsk($courseId, null, null, self::days($number + 1), self::times($number + 1)), null) instanceof ClassRequest ? 1 : 0;
                }
            }
        }
        foreach (self::SUGGESTIONS as $number => [$name, $description]) {
            $person = $people[($number * 3) % count($people)];
            if ($this->reader->hasSuggested($person->id, $name)) {
                continue;
            }
            $asked = $this->requests->request($person, new ClassRequestAsk(null, $name, $description, self::days($number), self::times($number + 1)), null);
            $made += $asked instanceof ClassRequest ? 1 : 0;
        }

        return $made;
    }

    /**
     * Whether a course has a published class with a meeting on the day of loading or later, where the
     * organization is: judged by the day and not the minute, so a class that starts between two loads of
     * one day keeps its course from being asked for at both.
     *
     * @param  SampleContext  $context  The load.
     * @param  string  $courseId  The course's public id.
     */
    private function hasClassFromToday(SampleContext $context, string $courseId): bool
    {
        $filter = new CalendarFilter($context->today(), null, courseId: $courseId, states: [EventState::Published]);

        return AreaSamples::every(fn (PageRequest $page): Page|Refusal => $this->lists->calendar($filter, true, $page, everyEvent: true)) !== [];
    }

    /**
     * Some days of the week that suit a person, by their place among those asking; none, for any, now and then.
     *
     * @param  int  $place  The person's place.
     * @return list<Weekday>
     */
    private static function days(int $place): array
    {
        $cases = Weekday::cases();

        return $place % 5 === 0 ? [] : [$cases[$place % 7], $cases[($place + 3) % 7]];
    }

    /**
     * Some times of day that suit a person, by their place among those asking; none, for any, now and then.
     *
     * @param  int  $place  The person's place.
     * @return list<TimeOfDay>
     */
    private static function times(int $place): array
    {
        $cases = TimeOfDay::cases();

        return $place % 4 === 0 ? [] : [$cases[$place % 3]];
    }
}
