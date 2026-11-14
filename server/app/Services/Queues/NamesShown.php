<?php

declare(strict_types=1);

namespace App\Services\Queues;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\QueueKey;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Queues\QueueFact;
use App\Support\Queues\QueueItemInPath;

/**
 * What a caller may see of the people on a queue's items (docs/design.md SEC-6, SEC-10, SEC-11, R106),
 * as the permission function answers it for each person, asked once a person.
 *
 * An item about a person is given only to a caller who may see everything the item tells of that person,
 * the classes its queue declares ({@see QueueKey::tells()}); any other caller is not given the item at
 * all, so the person on an item that is given is always shown. Of the other people an item names, who
 * took it and who wrote its notes, each is named only to a caller who may see their name.
 */
final readonly class NamesShown
{
    /**
     * @param  PermissionAnswer  $permissions  Says which classes the caller sees.
     */
    public function __construct(private PermissionAnswer $permissions) {}

    /**
     * Whether a caller may see a person's name.
     *
     * @param  Caller  $caller  Who is calling.
     * @return \Closure(Person): bool
     */
    public function for(Caller $caller): \Closure
    {
        $known = [];

        return function (Person $person) use ($caller, &$known): bool {
            return $known[$person->public_id] ??= in_array(VisibilityClass::Name, $this->permissions->visibleClasses($caller, $person->publicId()), true);
        };
    }

    /**
     * Whether a caller is given one item: an item the caller is not given is answered as not found, as
     * one that is not in the queue is.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  QueueItemInPath  $item  The item a path named.
     */
    public function gives(Caller $caller, QueueItemInPath $item): bool
    {
        $given = $this->itemsGiven($caller, $item->queue->declaration->key);

        return $given === null || $given($item->fact);
    }

    /**
     * Which of a queue's items a caller is given.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  QueueKey  $queue  The queue.
     * @return ?\Closure(QueueFact): bool Null when the caller is given every item: the queue tells
     *                                    nothing of a person, or the caller may see all it tells of
     *                                    everyone.
     */
    public function itemsGiven(Caller $caller, QueueKey $queue): ?\Closure
    {
        $tells = $queue->tells();
        $everyone = true;
        foreach ($tells as $class) {
            $everyone = $everyone && $this->permissions->holdsForEveryRecord($caller, $class->seenWith()) === true;
        }
        if ($everyone) {
            return null;
        }
        $known = [];

        return function (QueueFact $fact) use ($caller, $tells, &$known): bool {
            if ($fact->person === null) {
                return true;
            }

            return $known[$fact->person->public_id] ??= array_diff(
                array_map(static fn (VisibilityClass $class): string => $class->value, $tells),
                array_map(static fn (VisibilityClass $class): string => $class->value, $this->permissions->visibleClasses($caller, $fact->person->publicId())),
            ) === [];
        };
    }
}
