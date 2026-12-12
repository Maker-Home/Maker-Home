<?php

declare(strict_types=1);

namespace App\Services\TeachingOffers;

use App\Contracts\Tasks\TaskListReader;
use App\Enums\Tasks\TaskRecordType;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Models\TeachingOffers\TeachingOffer;
use App\Support\PublicId;
use App\Support\Tasks\TaskDetails;
use App\Support\Tasks\TeachingOfferDetails;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * The events role's task list of offers to teach (docs/design.md EVT-18, QUE-2, QUE-3): each open offer, about
 * its instructor, since it was made, oldest first, with the course's name, the class and its day for an
 * offer for a class, and how many starts an offer for a course gives. It leaves by itself when it is
 * accepted, declined or withdrawn; nothing is stored to say it is in the task list. A page is read in four
 * statements however many offers it holds: the offers, their instructors, their courses and their classes'
 * first starts.
 */
final readonly class TeachingOffersTaskList implements TaskListReader
{
    /**
     * @param  TeachingOfferTables  $tables  Whether the offers are kept yet.
     */
    public function __construct(private TeachingOfferTables $tables) {}

    /**
     * Every open offer.
     *
     * @return list<TaskDetails>
     */
    #[\Override]
    public function list(): array
    {
        return $this->tables->areThere() ? $this->getDetails(array_values($this->open()->orderBy('id')->get()->all())) : [];
    }

    /**
     * How many offers are open.
     */
    #[\Override]
    public function count(): int
    {
        return $this->tables->areThere() ? $this->open()->count() : 0;
    }

    /**
     * One offer, while it is open.
     *
     * @param  PublicId  $recordId  The offer's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?TaskDetails
    {
        return $this->tables->areThere() ? ($this->getDetails(array_values($this->open()->where('public_id', $recordId->value)->get()->all()))[0] ?? null) : null;
    }

    /**
     * The open offers.
     *
     * @return Builder<TeachingOffer>
     */
    private function open(): Builder
    {
        return TeachingOffer::query()->whereNull('ended_at');
    }

    /**
     * The items of some offers, with their instructors, their courses and their classes' first starts
     * each read in one statement.
     *
     * @param  list<TeachingOffer>  $offers  The offers.
     * @return list<TaskDetails>
     */
    private function getDetails(array $offers): array
    {
        if ($offers === []) {
            return [];
        }
        $people = Person::query()->whereKey(array_values(array_unique(array_map(static fn (TeachingOffer $offer): int => $offer->person_id, $offers))))->get()->keyBy('id');
        $courses = Course::query()->whereKey(array_values(array_unique(array_map(static fn (TeachingOffer $offer): int => $offer->course_id, $offers))))->pluck('name', 'id')->all();
        $eventKeys = array_values(array_unique(array_filter(array_map(static fn (TeachingOffer $offer): ?int => $offer->event_id, $offers), static fn (?int $key): bool => $key !== null)));
        $classes = [];
        if ($eventKeys !== []) {
            $first = EventMeeting::query()->toBase()->selectRaw('min(event_meetings.starts_at)')->whereColumn('event_meetings.event_id', 'events.id');
            foreach (Event::query()->whereKey($eventKeys)->select('events.*')->selectSub($first, 'first_start')->get()->all() as $event) {
                $start = $event->getAttribute('first_start');
                $classes[$event->id] = [$event->publicId(), is_string($start) ? CarbonImmutable::parse($start)->toDateTimeImmutable() : null];
            }
        }
        $items = [];
        foreach ($offers as $offer) {
            $person = $people->get($offer->person_id);
            $class = $offer->event_id === null ? null : ($classes[$offer->event_id] ?? null);
            $details = new TeachingOfferDetails((string) ($courses[$offer->course_id] ?? ''), $class[0] ?? null, $class[1] ?? null, $offer->event_id === null ? count($offer->startList()) : null);
            $items[] = new TaskDetails(TaskRecordType::TeachingOffer, $offer->publicId(), $person instanceof Person ? $person : null, $offer->created_at->toDateTimeImmutable(), teachingOffer: $details);
        }

        return $items;
    }
}
