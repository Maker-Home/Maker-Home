<?php

declare(strict_types=1);

namespace App\Services\EventListings;

use App\Contracts\Tasks\TaskListReader;
use App\Enums\Tasks\TaskRecordType;
use App\Support\EventListings\EventListingView;
use App\Support\PublicId;
use App\Support\Tasks\EventListingDetails;
use App\Support\Tasks\TaskDetails;

/**
 * The events role's task list of listings to post (docs/design.md EVT-38, QUE-2, QUE-3): each listing of an
 * event whose place takes it only by hand and that has something due, a post, a change or a cancel, with
 * its event and its place, since it was last written. It leaves by itself once a person marks it posted,
 * or once nothing is due; nothing is stored to say it is in the task list. Its items are about no person.
 */
final readonly class ListingsToPostTaskList implements TaskListReader
{
    /**
     * @param  EventListingRepository  $repository  The listings that wait.
     */
    public function __construct(private EventListingRepository $repository) {}

    /**
     * Every listing that waits, the oldest first.
     *
     * @return list<TaskDetails>
     */
    #[\Override]
    public function list(): array
    {
        return array_map(self::getTaskDetails(...), $this->repository->waiting());
    }

    /**
     * How many listings wait.
     */
    #[\Override]
    public function count(): int
    {
        return count($this->repository->waiting());
    }

    /**
     * One listing, while it waits.
     *
     * @param  PublicId  $recordId  The listing's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?TaskDetails
    {
        $listing = $this->repository->find($recordId->value);
        $view = $listing === null ? null : $this->repository->viewOf($listing);

        return $view !== null && $view->waits() ? self::getTaskDetails($view) : null;
    }

    /**
     * The item of a listing that waits.
     *
     * @param  EventListingView  $view  The listing.
     *
     * @throws \LogicException When it waits with nothing due or no place, which waiting rules out.
     */
    private static function getTaskDetails(EventListingView $view): TaskDetails
    {
        $due = $view->due ?? throw new \LogicException('A listing that waits has something due.');
        $place = $view->destination ?? throw new \LogicException('A listing that waits has a place.');

        return new TaskDetails(
            TaskRecordType::EventListing,
            $view->listing->publicId(),
            null,
            \DateTimeImmutable::createFromInterface($view->listing->updated_at),
            eventListing: new EventListingDetails($view->run->head->publicId(), $view->prepared->title ?? (string) $view->run->head->title, $place->id(), $place->name(), $due),
        );
    }
}
