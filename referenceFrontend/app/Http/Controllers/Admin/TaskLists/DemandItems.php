<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\TaskLists;

use App\ApiClient\ApiPool;
use App\ApiClient\Program;
use App\ApiClient\Session;
use App\ApiClient\Task;
use App\ApiClient\TaskListKey;
use App\Support\Portal\OnItsWayWords;

/**
 * What a task of the task lists of class demand says (docs/design.md QUE-3, EVT-18, EVT-20, EVT-41): a
 * program with unmet demand, or one that needs a teacher, by its name; a class that needs a teacher by its
 * title and first day, "Router Table, Saturday, March 14."; an open offer to teach by what it is for,
 * "Offer to teach: Router Table, Saturday, March 14." for a class, "Offer to teach: Woodshop basics" for a
 * program; and an open instructor application by its program, "Instructor application: Woodshop basics".
 * Each leads where {@see RecordLinks} says. A task names only its record, so each program and each class
 * is read once (`readProgram`, `readSession`); where it cannot be read, a program's task says nothing more,
 * and an offer for a class names its program.
 */
final readonly class DemandItems
{
    /** The task lists whose tasks are said here. */
    private const array TASK_LISTS = [TaskListKey::Demand, TaskListKey::NeedsTeacher, TaskListKey::TeachingOffers, TaskListKey::InstructorApplications];

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  RecordLinks  $links  Where each task leads.
     */
    public function __construct(
        private ApiPool $pool,
        private RecordLinks $links,
    ) {}

    /**
     * What each task of those task lists says, and where it leads.
     *
     * @param  list<Task>  $items  The page's tasks.
     * @return array<string, array{line: ?string, link: ?array{label: string, address: string}}> By the task's id, for the tasks of those task lists alone.
     */
    public function of(array $items): array
    {
        $shown = [];
        $sessions = [];
        foreach ($items as $item) {
            if (! in_array($item->taskListKey, self::TASK_LISTS, true)) {
                continue;
            }
            $type = $item->record->type instanceof \BackedEnum ? (string) $item->record->type->value : $item->record->type;
            $line = null;
            if ($item->instructorApplication !== null) {
                $line = 'Instructor application: '.$item->instructorApplication->programName;
            } elseif ($item->teachingOffer !== null) {
                $sessionId = $item->teachingOffer->sessionId;
                $session = $sessionId === null ? null : ($sessions[$sessionId] ??= $this->session($sessionId));
                $line = 'Offer to teach: '.($session instanceof Session ? self::classLine($session) : $item->teachingOffer->programName);
            } elseif ($type === 'program') {
                $program = $this->pool->readProgram($item->record->id)->answer();
                $line = $program instanceof Program ? $program->name : null;
            } elseif ($type === 'event') {
                $session = $sessions[$item->record->id] ??= $this->session($item->record->id);
                $line = $session instanceof Session ? self::classLine($session).'.' : null;
            }
            $shown[$item->id] = ['line' => $line, 'link' => $this->links->for($item)];
        }

        return $shown;
    }

    /**
     * A class, read by itself; false where it cannot be read.
     *
     * @param  string  $sessionId  The class.
     */
    private function session(string $sessionId): Session|false
    {
        $read = $this->pool->readSession($sessionId)->answer();

        return $read instanceof Session ? $read : false;
    }

    /**
     * A class by its title and its first day.
     *
     * @param  Session  $session  The class.
     */
    private static function classLine(Session $session): string
    {
        return $session->title.', '.OnItsWayWords::day($session->startsOn);
    }
}
