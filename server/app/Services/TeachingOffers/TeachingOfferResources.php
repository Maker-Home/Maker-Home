<?php

declare(strict_types=1);

namespace App\Services\TeachingOffers;

use App\Enums\TeachingOffers\TeachingOfferStatus;
use App\Http\Resources\ClassRequests\ClassSummary;
use App\Http\Resources\Reference;
use App\Http\Resources\TeachingOffers\TeachingOffer as TeachingOfferResource;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\TeachingOffers\TeachingOffer;
use App\Services\Events\EventRepository;
use App\Services\Events\EventRules;
use App\Support\Events\EventRuleSet;

/**
 * The answers of offers to teach (docs/design.md EVT-18): each with its instructor, its course, its class
 * and its status, for a page in a fixed number of statements.
 */
final readonly class TeachingOfferResources
{
    /**
     * @param  EventRepository  $events  The classes' first meetings.
     * @param  EventRules  $rules  Each class's title.
     */
    public function __construct(
        private EventRepository $events,
        private EventRules $rules,
    ) {}

    /**
     * The answers for offers, in the order given.
     *
     * @param  list<TeachingOffer>  $offers  The offers.
     * @return list<TeachingOfferResource>
     *
     * @throws \LogicException When an offer names a course not on record.
     */
    public function of(array $offers): array
    {
        if ($offers === []) {
            return [];
        }
        $people = Person::query()->whereKey(array_values(array_unique(array_map(static fn (TeachingOffer $offer): int => $offer->person_id, $offers))))->get()->keyBy('id');
        $courses = Course::query()->whereKey(array_values(array_unique(array_map(static fn (TeachingOffer $offer): int => $offer->course_id, $offers))))->get()->keyBy('id');
        $events = array_values(Event::query()->whereKey(array_values(array_unique(array_filter(array_map(static fn (TeachingOffer $offer): ?int => $offer->event_id, $offers)))))->get()->all());
        $meetings = $this->events->meetingsOf($events);
        $titles = array_map(static fn (EventRuleSet $set): string => $set->title, $this->rules->of($events));
        $classes = [];
        foreach ($events as $event) {
            $classes[$event->id] = new ClassSummary($event->publicId(), $titles[$event->id], ($meetings[$event->id] ?? [])[0]->starts_at ?? null);
        }

        return array_map(static function (TeachingOffer $offer) use ($people, $courses, $classes): TeachingOfferResource {
            $person = $people->get($offer->person_id);
            $course = $courses->get($offer->course_id);
            if (! $course instanceof Course) {
                throw new \LogicException('An offer to teach names a course on record.');
            }

            return new TeachingOfferResource(
                $offer->publicId(),
                $person instanceof Person ? Reference::of($person) : null,
                Reference::of($course),
                $offer->event_id === null ? null : ($classes[$offer->event_id] ?? null),
                $offer->startList(),
                $offer->note,
                TeachingOfferStatus::of($offer->ended_as),
                $offer->created_at,
                $offer->ended_at,
            );
        }, $offers);
    }
}
