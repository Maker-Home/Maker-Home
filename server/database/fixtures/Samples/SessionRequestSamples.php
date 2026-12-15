<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Contracts\SettingsReader;
use App\Enums\SessionRequests\SessionRequestsFrom;
use App\Enums\SessionRequests\TimeOfDay;
use App\Enums\SessionRequests\Weekday;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\SessionState;
use App\Models\SessionRequests\SessionRequest;
use App\Services\Programs\Programs;
use App\Services\SessionRequests\SessionRequestReader;
use App\Services\SessionRequests\SessionRequests;
use App\Services\Sessions\SessionLists;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use App\Support\SessionRequests\SessionRequestAsk;
use App\Support\SessionRequests\SessionRequestSettings;
use App\Support\Sessions\CalendarFilter;

/**
 * The chapter of session requests (docs/design.md EVT-17), made at the real now through the session requests
 * part, as each person would ask on the portal: for each program for everyone that is offered and has no
 * published class on the day of loading or later, a few of the set's people ask for it, each with
 * days and times of their own, the first sample member who signs in asks for the first three of them, and
 * two of the people suggest a class that does not exist yet. Every request
 * passes the checks of asking, so none is for a program with a class coming. A load adds only what is
 * missing: the askers are taken in the set's own order, the registrants and then the people by roster
 * number, whether this load made them or found them, and a person who has asked already is not asked
 * again, so a second load adds nothing, at any hour of the day. Where the setting lets only members ask,
 * it makes none.
 */
final readonly class SessionRequestSamples implements SampleChapter
{
    /** The roster number of the sample member who asks for several programs, the first who signs in. */
    private const int KEEN = 0;

    /** How many programs that member asks for. */
    private const int KEEN_ASKS = 3;

    /** The classes the set's people suggest: a name, what it would teach. */
    private const array SUGGESTIONS = [
        ['Intro to Soldering', "Learn to solder through-hole parts and build a small blinking light kit to take home.\nIrons and kits would be provided."],
        ['Resin Casting Basics', 'Mixing, pouring and demolding two-part resin, with silicone molds made from your own parts.'],
    ];

    /**
     * @param  SessionRequests  $requests  Makes each request.
     * @param  SessionRequestReader  $reader  The requests there already.
     * @param  Programs  $programs  Each program's record.
     * @param  SessionLists  $lists  The sessiones of a program from the day of loading on.
     * @param  SettingsReader  $settings  Who may ask.
     */
    public function __construct(
        private SessionRequests $requests,
        private SessionRequestReader $reader,
        private Programs $programs,
        private SessionLists $lists,
        private SettingsReader $settings,
    ) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'sessionRequests';
    }

    /**
     * What it holds.
     */
    #[\Override]
    public function words(): string
    {
        return 'session requests and suggestions';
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
     * Ask for the programs with no class coming, and make the suggestions, where they are not there yet.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        if ($this->settings->text(SessionRequestSettings::CLASS_REQUESTS_FROM) !== SessionRequestsFrom::Everyone->value) {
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
        foreach (array_values($context->programs) as $index => $details) {
            $program = $this->programs->record($details->id);
            if ($program === null || $program->retired_at !== null || $program->audience !== ProgramAudience::Everyone || $this->hasClassFromToday($context, $details->id)) {
                continue;
            }
            $askable[] = [$program, $details->id];
            for ($asker = 0; $asker < 2 + ($index % 4); $asker++) {
                $person = $people[$place++ % count($people)];
                if ($this->reader->openFor($person->id, $program->id) !== null) {
                    continue;
                }
                $asked = $this->requests->request($person, new SessionRequestAsk($details->id, null, null, self::days($place), self::times($place)), null);
                $made += $asked instanceof SessionRequest ? 1 : 0;
            }
        }
        $keen = $context->people[self::KEEN] ?? null;
        if ($keen !== null) {
            foreach (array_slice($askable, 0, self::KEEN_ASKS) as $number => [$program, $programId]) {
                if ($this->reader->openFor($keen->id, $program->id) === null) {
                    $made += $this->requests->request($keen, new SessionRequestAsk($programId, null, null, self::days($number + 1), self::times($number + 1)), null) instanceof SessionRequest ? 1 : 0;
                }
            }
        }
        foreach (self::SUGGESTIONS as $number => [$name, $description]) {
            $person = $people[($number * 3) % count($people)];
            if ($this->reader->hasSuggested($person->id, $name)) {
                continue;
            }
            $asked = $this->requests->request($person, new SessionRequestAsk(null, $name, $description, self::days($number), self::times($number + 1)), null);
            $made += $asked instanceof SessionRequest ? 1 : 0;
        }

        return $made;
    }

    /**
     * Whether a program has a published session on the day of loading or later, where the
     * organization is: judged by the day and not the minute, so a class that starts between two loads of
     * one day keeps its program from being asked for at both.
     *
     * @param  SampleContext  $context  The load.
     * @param  string  $programId  The program's public id.
     */
    private function hasClassFromToday(SampleContext $context, string $programId): bool
    {
        $filter = new CalendarFilter($context->today(), null, programId: $programId, states: [SessionState::Published]);

        return AreaSamples::every(fn (PageRequest $page): Page|Refusal => $this->lists->calendar($filter, true, $page, everySession: true)) !== [];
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
