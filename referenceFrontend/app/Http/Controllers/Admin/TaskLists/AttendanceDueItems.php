<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\TaskLists;

use App\ApiClient\ApiPool;
use App\ApiClient\Session;
use App\ApiClient\SessionInstructor;
use App\ApiClient\Task;
use App\ApiClient\TaskListKey;
use App\ApiClient\TaskRecordType;
use App\Services\Admin\CurrentPerson;
use App\Support\Portal\OnItsWayWords;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * What a task of the list "Attendance due" says (docs/design.md QUE-3, EVT-24): the class by its title
 * and first day and who teaches it, "Router Table, Saturday, March 14. Taught by Sample Teacher."; and
 * where it opens: the class's attendance page on the admin's side, for an admin who may read every session.
 * The task names only the session, so each is read (`readSession`). A class of another task list, one that needs
 * a teacher, is not this task list's. Where it cannot be read, the task says
 * nothing more, and still opens the attendance page.
 */
final readonly class AttendanceDueItems
{
    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $access  Whether the admin may open the attendance page.
     * @param  UrlGenerator  $urls  The attendance page.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $access,
        private UrlGenerator $urls,
    ) {}

    /**
     * What each task about a session says, and where it leads.
     *
     * @param  list<Task>  $items  The page's tasks.
     * @return array<string, array{line: ?string, link: ?array{label: string, address: string}}> By the task's id, for the tasks about a session alone.
     */
    public function of(array $items): array
    {
        $shown = [];
        foreach ($items as $item) {
            if ($item->record->type !== TaskRecordType::Event || $item->taskListKey !== TaskListKey::AttendanceDue) {
                continue;
            }
            $session = $this->pool->readSession($item->record->id)->answer();
            $shown[$item->id] = [
                'line' => $session instanceof Session ? self::line($session) : null,
                'link' => $this->access->mayCall('readSessionNeighbors')
                    ? ['label' => 'The attendance', 'address' => $this->urls->route('admin.sessions.attendance', ['sessionId' => $item->record->id])]
                    : null,
            ];
        }

        return $shown;
    }

    /**
     * The task's line: the class with its first day, and who teaches it.
     *
     * @param  Session  $session  The class.
     */
    private static function line(Session $session): string
    {
        $names = array_map(static fn (SessionInstructor $instructor): string => $instructor->name, $session->instructors ?? []);

        return $session->title.', '.OnItsWayWords::day($session->startsOn).'. '
            .($names === [] ? 'Nobody teaches it.' : 'Taught by '.implode(', ', $names).'.');
    }
}
