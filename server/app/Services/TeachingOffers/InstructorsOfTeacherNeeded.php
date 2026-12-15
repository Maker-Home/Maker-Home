<?php

declare(strict_types=1);

namespace App\Services\TeachingOffers;

use App\Contracts\Notifications\NotificationReceivers;
use App\Contracts\Sessions\ProgramInstructorList;
use App\Models\People\Person;
use App\Services\Notifications\NoticeValues;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;

/**
 * Who is told that a program or a class needs a teacher (docs/design.md EVT-18, W-51, NTF-1): each person on
 * the list of instructors of the program the hook `program.teacherNeeded` or `session.teacherNeeded` names who
 * is active for it (CERT-11), by the channels each chose, with what {@see TeacherNeededValues} says of it.
 * The notice is sent after the hook, so what it names is read as it stands now: nobody is told of a program
 * or a class that needs no teacher any more.
 */
final readonly class InstructorsOfTeacherNeeded implements NotificationReceivers
{
    /**
     * @param  ProgramInstructorList  $programInstructors  Who on the program's list is active for it.
     * @param  TeacherNeededValues  $teacherNeeded  What the notice says.
     * @param  NoticeValues  $values  The values every notice to a person is filled with.
     */
    public function __construct(
        private ProgramInstructorList $programInstructors,
        private TeacherNeededValues $teacherNeeded,
        private NoticeValues $values,
    ) {}

    /**
     * Each of the program's active instructors, while the program or the class still needs a teacher.
     *
     * @param  NotificationEntry  $entry  The notification.
     * @param  HookAnnouncement  $hook  The hook.
     *
     * @throws \LogicException When the hook names no program.
     */
    #[\Override]
    public function getTargets(NotificationEntry $entry, HookAnnouncement $hook): array
    {
        $found = $this->teacherNeeded->of($hook, $entry->key);
        if ($found === null) {
            return [];
        }
        [$program, $values] = $found;
        $targets = [];
        foreach (Person::query()->whereKey($this->programInstructors->listActiveInstructors($program->id))->orderBy('id')->get()->all() as $person) {
            $targets[] = new NotificationTarget(Recipient::person($person), [...$this->values->of($person, $hook), ...$values]);
        }

        return $targets;
    }
}
