<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Contracts\SettingsReader;
use App\Enums\ClassRequests\ClassRequestsFrom;
use App\Enums\ClassRequests\TimeOfDay;
use App\Enums\ClassRequests\Weekday;
use App\Enums\Events\EventAudience;
use App\Models\ClassRequests\ClassRequest;
use App\Services\ClassRequests\ClassRequestReader;
use App\Services\ClassRequests\ClassRequests;
use App\Services\Courses\Courses;
use App\Support\ClassRequests\ClassRequestAsk;
use App\Support\ClassRequests\ClassRequestSettings;

/**
 * The chapter of class requests (docs/design.md EVT-17), made at the real now through the class requests
 * part, as each person would ask on the portal: for each course for everyone that is offered and has no
 * class coming, a few of the set's people ask for it, each with days and times of their own, and two of
 * them suggest a class that does not exist yet. Every request passes the checks of asking, so none is
 * for a course with a class coming. A load adds only what is missing: a person who has asked already is
 * not asked again, so a second load adds nothing. Where the setting lets only members ask, it makes none.
 */
final readonly class ClassRequestSamples implements SampleChapter
{
    /** The classes the set's people suggest: a name, what it would teach. */
    private const array SUGGESTIONS = [
        ['Intro to Soldering', "Learn to solder through-hole parts and build a small blinking light kit to take home.\nIrons and kits would be provided."],
        ['Resin Casting Basics', 'Mixing, pouring and demolding two-part resin, with silicone molds made from your own parts.'],
    ];

    /**
     * @param  ClassRequests  $requests  Makes each request.
     * @param  ClassRequestReader  $reader  The requests there already, and the coming classes.
     * @param  Courses  $courses  Each course's record.
     * @param  SettingsReader  $settings  Who may ask.
     */
    public function __construct(
        private ClassRequests $requests,
        private ClassRequestReader $reader,
        private Courses $courses,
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
        $people = [...$context->registrants, ...array_values($context->people)];
        if ($people === []) {
            return 0;
        }
        $made = 0;
        $place = 0;
        foreach (array_values($context->courses) as $index => $facts) {
            $course = $this->courses->record($facts->id);
            if ($course === null || $course->retired_at !== null || $course->audience !== EventAudience::Everyone || $this->reader->comingClassOf($course->id) !== null) {
                continue;
            }
            for ($asker = 0; $asker < 2 + ($index % 4); $asker++) {
                $person = $people[$place++ % count($people)];
                if ($this->reader->openFor($person->id, $course->id) !== null) {
                    continue;
                }
                $asked = $this->requests->request($person, new ClassRequestAsk($facts->id, null, null, self::days($place), self::times($place)), null);
                $made += $asked instanceof ClassRequest ? 1 : 0;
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
