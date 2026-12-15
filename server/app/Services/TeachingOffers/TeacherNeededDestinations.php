<?php

declare(strict_types=1);

namespace App\Services\TeachingOffers;

use App\Contracts\Notifications\NotificationReceivers;
use App\Services\Notifications\NoticeValues;
use App\Services\Notifications\NotificationWordings;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\TransportDestination;

/**
 * Where a program or a class that needs a teacher is posted (docs/design.md EVT-18, SLK-5, SLK-8, SLK-9):
 * each destination an admin set for the notification, filled with what {@see TeacherNeededValues} says of
 * it, the same as the program's instructors are told, with the link to the Teaching page. It names no
 * person: the demand is a number. Nothing is posted where no destination is set, or once the program or the class
 * needs no teacher any more.
 */
final readonly class TeacherNeededDestinations implements NotificationReceivers
{
    /**
     * @param  NotificationWordings  $wordings  The destinations set for it.
     * @param  TeacherNeededValues  $teacherNeeded  What the post says.
     * @param  NoticeValues  $values  The organization's name and the time.
     */
    public function __construct(
        private NotificationWordings $wordings,
        private TeacherNeededValues $teacherNeeded,
        private NoticeValues $values,
    ) {}

    /**
     * Every destination set for it, while the program or the class still needs a teacher.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  The hook.
     *
     * @throws \LogicException When the hook names no program.
     */
    #[\Override]
    public function getTargets(NotificationEntry $entry, HookAnnouncement $hook): array
    {
        $destinations = $this->wordings->destinationsOf($entry);
        if ($destinations === []) {
            return [];
        }
        $found = $this->teacherNeeded->of($hook, $entry->key);
        if ($found === null) {
            return [];
        }
        $values = [...$this->values->general($hook), ...$found[1]];

        return array_map(static fn (TransportDestination $destination): NotificationTarget => new NotificationTarget(Recipient::destination($destination), $values), $destinations);
    }
}
