<?php

declare(strict_types=1);

namespace App\Services\EventListings;

use App\Contracts\Queues\QueueReader;
use App\Enums\Queues\QueueRecordType;
use App\Support\EventListings\EventListingView;
use App\Support\PublicId;
use App\Support\Queues\EventListingFacts;
use App\Support\Queues\QueueFact;

/**
 * The events role's queue of listings to post (docs/design.md EVT-38, QUE-2, QUE-3): each listing of an
 * event whose place takes it only by hand and that has something due, a post, a change or a cancel, with
 * its event and its place, since it was last written. It leaves by itself once a person marks it posted,
 * or once nothing is due; nothing is stored to say it is in the queue. Its items are about no person.
 */
final readonly class ListingsToPostQueue implements QueueReader
{
    /**
     * @param  EventListingBook  $book  The listings that wait.
     */
    public function __construct(private EventListingBook $book) {}

    /**
     * Every listing that waits, the oldest first.
     *
     * @return list<QueueFact>
     */
    #[\Override]
    public function items(): array
    {
        return array_map(self::factOf(...), $this->book->waiting());
    }

    /**
     * How many listings wait.
     */
    #[\Override]
    public function count(): int
    {
        return count($this->book->waiting());
    }

    /**
     * One listing, while it waits.
     *
     * @param  PublicId  $recordId  The listing's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?QueueFact
    {
        $listing = $this->book->find($recordId->value);
        $view = $listing === null ? null : $this->book->viewOf($listing);

        return $view !== null && $view->waits() ? self::factOf($view) : null;
    }

    /**
     * The item of a listing that waits.
     *
     * @param  EventListingView  $view  The listing.
     *
     * @throws \LogicException When it waits with nothing due or no place, which waiting rules out.
     */
    private static function factOf(EventListingView $view): QueueFact
    {
        $due = $view->due ?? throw new \LogicException('A listing that waits has something due.');
        $place = $view->place ?? throw new \LogicException('A listing that waits has a place.');

        return new QueueFact(
            QueueRecordType::EventListing,
            $view->listing->publicId(),
            null,
            \DateTimeImmutable::createFromInterface($view->listing->updated_at),
            eventListing: new EventListingFacts($view->run->head->publicId(), $view->prepared->title ?? (string) $view->run->head->title, $place->id(), $place->name(), $due),
        );
    }
}
