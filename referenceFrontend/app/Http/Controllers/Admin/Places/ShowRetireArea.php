<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Places;

use App\ApiClient\AreaRetirementPreview;
use App\ApiClient\HardwareLocationType;
use App\ApiClient\Refusal;
use App\ApiClient\RetirementItem;
use App\ApiClient\RetirementPart;
use App\Http\Controllers\Admin\Courses\CourseWords;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Admin\Places;
use App\Support\Admin\AreaTree;
use App\Support\Admin\PlaceAgeWords;
use App\Support\Admin\PlaceShown;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/areas/{areaId}/delete`: the dialog that deletes an area (docs/design.md ACC-29). It reads
 * what deleting would move from the API (previewAreaRetirement) and names each: the areas, tools and
 * hardware inside, the coming events held in it with their next meeting's day, the events and courses
 * whose access opens it, the certifications that belong to it and, where an area takes them, the age rules
 * that area takes, each part with how many more there are that the person can't see. It names the events
 * and courses whose door kept unlocked is turned off by the move, says how many people registered for the
 * published events moved are told of it and may cancel for a full refund, and says that past events keep
 * the area. Where the API says an area must take what moves, it asks "Move what is inside to", offering the areas
 * the person may manage that are not deleted, drawn as their tree, never the area itself or one inside it.
 * The area's page and the Areas page open it in a modal, and it is a page of its own with script off.
 */
final readonly class ShowRetireArea
{
    /** How a meeting's day is shown: the weekday, the month and the day. */
    private const string DAY = 'l, F j';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  Places  $places  The area, what deleting it moves and the areas to choose from.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  OrganizationTime  $time  The organization's time zone, for a meeting's day.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private Places $places,
        private AdminResponses $pages,
        private OrganizationTime $time,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request.
     */
    public function __invoke(Request $request): Response
    {
        $this->access->token();
        $placeId = PlaceType::requiredId($request);
        $title = 'Delete an area';
        $place = $this->places->read(HardwareLocationType::Area, $placeId);
        if ($place instanceof Refusal) {
            return $this->pages->refusedPage($place, 'readArea', $title);
        }
        $preview = $this->places->retirementPreview($placeId);
        if ($preview instanceof Refusal) {
            return $this->pages->refusedPage($preview, 'previewAreaRetirement', $title);
        }
        $areas = [];
        if ($preview->moveToNeeded) {
            $all = $this->places->all(HardwareLocationType::Area);
            if ($all instanceof Refusal) {
                return $this->pages->refusedPage($all, 'listAreas', $title);
            }
            $manageable = $this->places->manageableAreas();
            if ($manageable instanceof Refusal) {
                return $this->pages->refusedPage($manageable, 'listAreas', $title);
            }
            $mayTake = array_flip(array_map(static fn (array $row): string => $row['area']->id, AreaTree::of($all)->choicesFor($placeId)->rows));
            $areas = AreaTree::of(array_values(array_filter($manageable, static fn (PlaceShown $one): bool => isset($mayTake[$one->id]))))->rows;
        }

        $groups = $this->groups($preview, $place);
        $unlocks = [
            ['testid' => 'unlockOffEvent', 'lines' => array_map(static fn (RetirementItem $item): string => 'Event: '.$item->name, $preview->eventUnlocksTurnedOff->items), 'more' => self::more($preview->eventUnlocksTurnedOff)],
            ['testid' => 'unlockOffCourse', 'lines' => array_map(static fn (RetirementItem $item): string => 'Course: '.$item->name, $preview->courseUnlocksTurnedOff->items), 'more' => self::more($preview->courseUnlocksTurnedOff)],
        ];

        return new Response($this->views->make('admin.places.retire', [
            'place' => $place,
            'groups' => $groups,
            'unseen' => array_sum(array_map(static fn (array $group): int => $group['more'], $groups)) > 0,
            'hardware' => $preview->hardware->total > 0,
            'unlocks' => array_values(array_filter($unlocks, static fn (array $group): bool => $group['lines'] !== [] || $group['more'] > 0)),
            'notified' => self::notified($preview->notifiedEvents, $preview->notifiedPeople),
            'moveToNeeded' => $preview->moveToNeeded,
            'areas' => $areas,
        ])->render());
    }

    /**
     * How many of a part the person can't see.
     *
     * @param  RetirementPart  $part  The part.
     */
    private static function more(RetirementPart $part): int
    {
        return max(0, $part->total - count($part->items));
    }

    /**
     * What the dialog says of the people told of the move: how many people, and for how many of the
     * events; null where nobody is told.
     *
     * @param  int  $events  How many of the events moved are published.
     * @param  int  $people  How many people are registered for them.
     */
    private static function notified(int $events, int $people): ?string
    {
        if ($events === 0 || $people === 0) {
            return null;
        }
        $who = $people === 1 ? '1 person' : $people.' people';
        $which = $events === 1 ? 'one of these events' : $events.' of these events';

        return $who.' registered for '.$which.($people === 1 ? ' is' : ' are').' told of the move, and may cancel for a full refund.';
    }

    /**
     * What moves, by part, in the dialog's order: each line's words, and how many more there are that the
     * person can't see.
     *
     * @param  AreaRetirementPreview  $preview  What deleting it would move.
     * @param  PlaceShown  $place  The area, whose bands name each age line.
     * @return list<array{testid: string, lines: list<string>, more: int}>
     */
    private function groups(AreaRetirementPreview $preview, PlaceShown $place): array
    {
        $zone = $this->time->zone();
        $named = static fn (RetirementPart $part, string $words): array => array_map(static fn (RetirementItem $item): string => sprintf($words, $item->name), $part->items);
        $more = self::more(...);
        $until = [];
        foreach ($place->ageLines ?? [] as $band) {
            $until[$band->fromAge] = $band->untilAge;
        }
        $events = [];
        foreach ($preview->comingEvents->items as $event) {
            $events[] = 'Event: '.$event->name.', '.$event->nextMeetingStart->setTimezone($zone)->format(self::DAY);
        }
        $ages = [];
        // Without an area to take them, the age rules stay on the area deleted.
        foreach ($preview->moveToNeeded ? $preview->ageLines : [] as $line) {
            $ages[] = 'Age rules, where the area you choose is less strict: '.CourseWords::band($line->fromAge, $until[$line->fromAge] ?? null).': '.PlaceAgeWords::inForce($line->line);
        }

        return array_values(array_filter([
            ['testid' => 'movesArea', 'lines' => $named($preview->areas, 'Area: %s, with everything inside it'), 'more' => $more($preview->areas)],
            ['testid' => 'movesTool', 'lines' => $named($preview->tools, 'Tool: %s'), 'more' => $more($preview->tools)],
            ['testid' => 'movesHardware', 'lines' => $named($preview->hardware, 'Hardware: %s'), 'more' => $more($preview->hardware)],
            ['testid' => 'movesEvent', 'lines' => $events, 'more' => max(0, $preview->comingEvents->total - count($preview->comingEvents->items))],
            ['testid' => 'movesEventAccess', 'lines' => $named($preview->eventAccess, 'Access of the event %s'), 'more' => $more($preview->eventAccess)],
            ['testid' => 'movesCourseAccess', 'lines' => $named($preview->courseAccess, 'Access of the course %s'), 'more' => $more($preview->courseAccess)],
            ['testid' => 'movesCertification', 'lines' => $named($preview->certifications, 'Certification managed here: %s'), 'more' => $more($preview->certifications)],
            ['testid' => 'movesAgeLine', 'lines' => $ages, 'more' => 0],
        ], static fn (array $group): bool => $group['lines'] !== [] || $group['more'] > 0));
    }
}
