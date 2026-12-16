<?php

/*
 * The admin screens' task lists (docs/design.md QUE-1, QUE-2, QUE-3, QUE-4): a task list's tasks, and assigning,
 * unassigning, resolving one, and its notes with adding one; one task of the security events task list read; every task list's
 * settings listed, and one task list's settings read and changed. The list of the task lists the person works is
 * the admin home.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\TaskLists\AddTaskNote;
use App\Http\Controllers\Admin\TaskLists\ChangeTaskList;
use App\Http\Controllers\Admin\TaskLists\ClearTaskAssignee;
use App\Http\Controllers\Admin\TaskLists\FindTaskAssignee;
use App\Http\Controllers\Admin\TaskLists\ListTaskListSettings;
use App\Http\Controllers\Admin\TaskLists\ResolveTask;
use App\Http\Controllers\Admin\TaskLists\SetTaskAssignee;
use App\Http\Controllers\Admin\TaskLists\ShowSecurityEvent;
use App\Http\Controllers\Admin\TaskLists\ShowTaskList;
use App\Http\Controllers\Admin\TaskLists\ShowTaskListSettings;
use App\Http\Controllers\Admin\TaskLists\ShowTaskNotes;
use App\Http\Middleware\RequireSignIn;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/task-lists')->middleware(RequireSignIn::ALIAS)->name('admin.taskLists.')->group(function (): void {
    Route::get('/', ListTaskListSettings::class)->name('index');
    Route::get('/security-events/events/{securityEventId}', ShowSecurityEvent::class)->where('securityEventId', Ids::PATTERN)->name('securityEvent');
    Route::get('/{taskListKey}', ShowTaskList::class)->name('show');
    Route::get('/{taskListKey}/settings', ShowTaskListSettings::class)->name('settings');
    Route::post('/{taskListKey}/settings', ChangeTaskList::class)->name('change');
    Route::match(['GET', 'POST'], '/{taskListKey}/tasks/{taskId}/assignee/find', FindTaskAssignee::class)->name('findAssignee');
    Route::post('/{taskListKey}/tasks/{taskId}/assignee', SetTaskAssignee::class)->name('assign');
    Route::post('/{taskListKey}/tasks/{taskId}/unassign', ClearTaskAssignee::class)->name('unassign');
    Route::post('/{taskListKey}/tasks/{taskId}/resolve', ResolveTask::class)->name('resolve');
    Route::get('/{taskListKey}/tasks/{taskId}/notes', ShowTaskNotes::class)->name('notes');
    Route::post('/{taskListKey}/tasks/{taskId}/notes', AddTaskNote::class)->name('note');
});
