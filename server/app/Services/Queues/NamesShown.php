<?php

declare(strict_types=1);

namespace App\Services\Queues;

use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\VisibleClassesOfMany;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\QueueKey;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Permissions\ToldClasses;
use App\Support\Queues\QueueFact;
use App\Support\Queues\QueueItemFactsShown;

/**
 * What a caller may see of the people on a queue's items (docs/design.md SEC-6, SEC-10, SEC-11, R106),
 * as the permission function answers it for each person: once a person for the names, and for every
 * person on a queue's items at once for which items are given, so a list or a count reads no more with
 * more people on it.
 *
 * An item about a person is given only to a caller who may see everything the item tells of that person,
 * the classes its queue declares ({@see QueueKey::tells()}); any other caller is not given the item at
 * all, so the person on an item that is given is always shown. That is the rule the permission function
 * asks of an item a path names ({@see ToldClasses}), so an item not given in a list is not found by its
 * id either. Of the other people an item names, who took it and who wrote its notes, each is named only
 * to a caller who may see their name.
 */
final readonly class NamesShown
{
    /**
     * @param  PermissionAnswer  $permissions  Says which classes the caller sees.
     * @param  VisibleClassesOfMany  $many  Says it for many people at once.
     */
    public function __construct(
        private PermissionAnswer $permissions,
        private VisibleClassesOfMany $many,
    ) {}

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
     * Which of the facts that lead to where an item is worked a caller may see, each asked once.
     *
     * @param  Caller  $caller  Who is calling.
     */
    public function factsFor(Caller $caller): QueueItemFactsShown
    {
        return new QueueItemFactsShown(
            $this->permissions->holdsForEveryRecord($caller, Permission::SystemSecurityEventView) === true,
            $this->permissions->holdsForEveryRecord($caller, Permission::SystemPluginFaultView) === true,
            $this->permissions->holdsForEveryRecord($caller, Permission::SystemBackupView) === true,
        );
    }

    /**
     * Which of a queue's items a caller is given.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  QueueKey  $queue  The queue.
     * @return ?\Closure(list<QueueFact>): list<QueueFact> Of some items, those given, in their order, with
     *                                                     what the caller sees of every person on them
     *                                                     read at once; null when the caller is given
     *                                                     every item: the queue tells nothing of a person,
     *                                                     or the caller may see all it tells of everyone.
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

        return function (array $facts) use ($caller, $tells): array {
            $people = [];
            foreach ($facts as $fact) {
                if ($fact->person !== null) {
                    $people[$fact->person->public_id] = $fact->person;
                }
            }
            $visible = $this->many->visibleClassesOfMany($caller, array_values($people));

            return array_values(array_filter($facts, static fn (QueueFact $fact): bool => $fact->person === null || ToldClasses::allSeen($tells, $visible[$fact->person->public_id] ?? [])));
        };
    }
}
