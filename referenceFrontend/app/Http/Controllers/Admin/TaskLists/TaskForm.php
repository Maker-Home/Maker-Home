<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\TaskLists;

use App\ApiClient\TaskListKey;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * What the forms on one task share: the task list the path names, the name each form has on the
 * page, and the task list's page to go back to, with the assignee, the order and the page of the list it was
 * shown with. A task a form answered for may have left that page meanwhile (resolved by another, or its
 * fact changed): the page then shows the answer above the list ({@see itemOf()}).
 */
final readonly class TaskForm
{
    /**
     * @param  UrlGenerator  $urls  The task list's page.
     */
    public function __construct(private UrlGenerator $urls) {}

    /**
     * The task list a path's key names.
     *
     * @param  string  $taskListKey  The key, from the path.
     *
     * @throws NotFoundHttpException For a key that is no task list's.
     */
    public function taskList(string $taskListKey): TaskListKey
    {
        return TaskListKey::tryFrom($taskListKey) ?? throw new NotFoundHttpException;
    }

    /**
     * The name on the page of one task's form.
     *
     * @param  string  $action  `row`, the form of the row's acts, which assigns, unassigns and resolves, or `note`.
     * @param  string  $taskId  The task's id.
     */
    public static function name(string $action, string $taskId): string
    {
        return $action.'-'.$taskId;
    }

    /**
     * The task a form's name on the page is about.
     *
     * @param  ?string  $form  The form's name, as a refusal flashed it.
     * @return ?string Null where it is no task form's name.
     */
    public static function itemOf(?string $form): ?string
    {
        return $form !== null && preg_match('/^(?:row|note)-(.+)$/', $form, $parts) === 1 ? $parts[1] : null;
    }

    /**
     * The task list's page, with the assignee, the order and the list's cursor the form was sent from, as the
     * page's own reader takes them, which drops a value the list does not allow.
     *
     * @param  Request  $request  The form's request.
     * @param  TaskListKey  $taskList  The task list.
     */
    public function backTo(Request $request, TaskListKey $taskList): string
    {
        return $this->urls->route('admin.taskLists.show', ['taskListKey' => $taskList->value, ...self::kept($request->all())]);
    }

    /**
     * Of some fields, those of the list's address a task's form carries back, each a text that is not empty.
     *
     * @param  array<array-key, mixed>  $fields  The fields, as a request or a query holds them.
     * @return array<string, string>
     */
    public static function kept(array $fields): array
    {
        $kept = [];
        foreach (TasksList::KEPT as $field) {
            $value = $fields[$field] ?? null;
            if (is_string($value) && $value !== '' && mb_strlen($value) <= 1000) {
                $kept[$field] = $value;
            }
        }

        return $kept;
    }
}
