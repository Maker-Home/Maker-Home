<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\TaskLists;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\TaskList;
use App\ApiClient\TaskListKey;
use App\ApiClient\TaskListList;
use App\ApiClient\TaskListSummary;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/task-lists`: every task list there is, each with how many roles it is given to and where it posts
 * (docs/design.md QUE-3, QUE-4, listTaskLists, readTaskList), leading to its settings. The task lists are the
 * catalogue's task list keys, read in one call: listTaskLists gives each task list the person works with its roles
 * and where it posts, as the settings' permission shows them, and one page holds the catalogue. A key the list does
 * not give, as one the person works no role of, is read alone (readTaskList), so a holder of the settings'
 * permission who works no task list still reaches every task list's settings. A key the server answers as not
 * found, or refuses at the records, is a task list no part of it declares yet or one the person does not reach,
 * and is not listed; a task list the API refuses otherwise shows its refusal in its place. Where the person
 * reaches no task list and the API refused at least one for a missing permission, the page is the one refused
 * page, which says what the page is and the permission missing, as every refused list does. A task list's
 * settings open in a modal over the list, and their save redraws the list in place ({@see LIST}).
 */
final readonly class ListTaskListSettings
{
    /** The part that holds the list of task lists, which a save of a task list's settings redraws. */
    public const string LIST = 'taskListsList';

    /** The page's title. */
    public const string TITLE = 'Task lists';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  RefusalsForPeople  $refusals  Makes a task list's refusal fit to show.
     * @param  AdminResponses  $responses  The refused page.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private RefusalsForPeople $refusals,
        private AdminResponses $responses,
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        $this->access->token();
        // The person's task lists in one call, with the organization; a key the list does not give, with its
        // settings, read alone in one round after it.
        $listed = $this->pool->listTaskLists(null, count(TaskListKey::cases()))->answer();
        $given = [];
        if ($listed instanceof TaskListList) {
            foreach ($listed->items as $row) {
                $key = $row->key instanceof TaskListKey ? $row->key->value : $row->key;
                if ($row->roleIds !== null && $row->posting !== null) {
                    $given[$key] = $row;
                }
            }
        }
        $asked = [];
        foreach (TaskListKey::cases() as $key) {
            if (! isset($given[$key->value])) {
                $asked[$key->value] = $this->pool->readTaskList($key);
            }
        }
        $this->pool->send();
        $taskLists = [];
        $missing = null;
        foreach (TaskListKey::cases() as $key) {
            $taskList = $given[$key->value] ?? ($asked[$key->value] ?? null)?->answer();
            if ($taskList === null) {
                continue;
            }
            if ($taskList instanceof TaskListSummary) {
                $taskLists[$key->value] = $taskList;

                continue;
            }
            if ($taskList instanceof Refusal && $taskList->error->code === RefusalCode::PermissionMissing->value) {
                $missing ??= $taskList;

                continue;
            }
            if ($taskList instanceof Refusal && $taskList->error->code === RefusalCode::NotFound->value) {
                continue;
            }
            $taskLists[$key->value] = $taskList instanceof TaskList ? $taskList : $this->refusals->forPerson($taskList, 'readTaskList');
        }
        if ($taskLists === [] && $missing !== null) {
            return $this->responses->refusedPage($missing, 'readTaskList', self::TITLE);
        }

        return new Response($this->views->make('admin.taskLists.index', ['taskLists' => $taskLists])->render());
    }
}
