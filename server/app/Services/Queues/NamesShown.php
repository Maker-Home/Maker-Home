<?php

declare(strict_types=1);

namespace App\Services\Queues;

use App\Contracts\PermissionAnswer;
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
 * as the permission function answers it for each person, asked once a person.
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
     * Which of the facts that lead to where an item is worked a caller may see, each asked once.
     *
     * @param  Caller  $caller  Who is calling.
     */
    public function factsFor(Caller $caller): QueueItemFactsShown
    {
        return new QueueItemFactsShown(
            $this->permissions->holdsForEveryRecord($caller, Permission::SystemRateLimitView) === true,
            $this->permissions->holdsForEveryRecord($caller, Permission::SystemProviderView) === true,
            $this->permissions->holdsForEveryRecord($caller, Permission::SystemBackupView) === true,
        );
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

            return $known[$fact->person->public_id] ??= ToldClasses::allSeen($tells, $this->permissions->visibleClasses($caller, $fact->person->publicId()));
        };
    }
}
