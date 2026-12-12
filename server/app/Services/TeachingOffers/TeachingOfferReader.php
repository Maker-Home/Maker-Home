<?php

declare(strict_types=1);

namespace App\Services\TeachingOffers;

use App\Enums\TeachingOffers\TeachingOfferStatus;
use App\Models\People\Person;
use App\Models\TeachingOffers\TeachingOffer;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Offers to teach as they stand (docs/design.md EVT-18): one by its id, an instructor's open one for a
 * course or a class, and the pages of a list. It writes nothing.
 */
final readonly class TeachingOfferReader
{
    /**
     * @param  CursorPager  $pager  Pages a list.
     */
    public function __construct(private CursorPager $pager) {}

    /**
     * An offer by its public id; null for none.
     *
     * @param  string  $publicId  Its public id.
     */
    public function find(string $publicId): ?TeachingOffer
    {
        return TeachingOffer::query()->where('public_id', $publicId)->first();
    }

    /**
     * The open offer an instructor has for a course itself, or for one class of it; null for none.
     *
     * @param  int  $personKey  The instructor's row key.
     * @param  int  $courseKey  The course's row key.
     * @param  ?int  $eventKey  The class's row key; null for the course itself.
     */
    public function openFor(int $personKey, int $courseKey, ?int $eventKey): ?TeachingOffer
    {
        $query = TeachingOffer::query()->where('person_id', $personKey)->whereNull('ended_at');

        return ($eventKey === null ? $query->where('course_id', $courseKey)->whereNull('event_id') : $query->where('event_id', $eventKey))->first();
    }

    /**
     * The name of the course an offer is for, as a notice to a role names the offer; null for none.
     *
     * @param  string  $publicId  The offer's public id.
     */
    public function courseNameOf(string $publicId): ?string
    {
        $name = TeachingOffer::query()->join('courses', 'courses.id', '=', 'teaching_offers.course_id')->where('teaching_offers.public_id', $publicId)->value('courses.name');

        return is_string($name) ? $name : null;
    }

    /**
     * Whether a person has any open offer.
     *
     * @param  int  $personKey  The person's row key.
     */
    public function hasOpen(int $personKey): bool
    {
        return TeachingOffer::query()->where('person_id', $personKey)->whereNull('ended_at')->exists();
    }

    /**
     * One page of a person's offers, or of everyone's, newest first.
     *
     * @param  ?Person  $person  The person; null for everyone's.
     * @param  ?int  $courseKey  Only offers for this course or a class of it; null for any.
     * @param  ?int  $eventKey  Only offers naming this class; null for any.
     * @param  ?TeachingOfferStatus  $status  Only offers of this status; null for any.
     * @param  PageRequest  $page  The page.
     * @return Page<TeachingOffer>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(?Person $person, ?int $courseKey, ?int $eventKey, ?TeachingOfferStatus $status, PageRequest $page): Page|Refusal
    {
        $query = TeachingOffer::query()->orderByDesc('id');
        if ($person !== null) {
            $query->where('person_id', $person->id);
        }
        if ($courseKey !== null) {
            $query->where('course_id', $courseKey);
        }
        if ($eventKey !== null) {
            $query->where('event_id', $eventKey);
        }
        match ($status) {
            null => null,
            TeachingOfferStatus::Open => $query->whereNull('ended_at'),
            default => $query->where('ended_as', $status->value),
        };

        /** @var Builder<Model> $paged The pager takes any model's query. */
        $paged = $query;

        /** @var Page<TeachingOffer>|Refusal */
        return $this->pager->page($paged, $page);
    }
}
