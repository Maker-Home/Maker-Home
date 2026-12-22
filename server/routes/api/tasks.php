<?php

/*
 * The operations of the task lists tag (docs/design.md QUE-1 to QUE-4, D155): the caller's task lists, a task list's
 * settings, its tasks, and assigning, unassigning, resolving and noting a task. Loaded under /api/v1 in the
 * api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Tasks\AddTaskNote;
use App\Http\Controllers\Api\Tasks\ChangeTaskList;
use App\Http\Controllers\Api\Tasks\ClearTaskAssignee;
use App\Http\Controllers\Api\Tasks\ListTaskLists;
use App\Http\Controllers\Api\Tasks\ListTasks;
use App\Http\Controllers\Api\Tasks\ReadTaskList;
use App\Http\Controllers\Api\Tasks\ResolveTask;
use App\Http\Controllers\Api\Tasks\SetTaskAssignee;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use Illuminate\Support\Facades\Route;

Route::get('/taskLists', [ListTaskLists::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'task', onlyFor: [Relationship::TaskListRole], ownRecords: true),
    // A reader of the task lists' settings is given every task list with them.
    AlsoAsks::using('system.taskList.view'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/taskLists/{taskListKey}', [ReadTaskList::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::patch('/taskLists/{taskListKey}', [ChangeTaskList::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference),
    RequireIfMatch::of('taskListKey'),
]);
Route::get('/taskLists/{taskListKey}/tasks', [ListTasks::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::TaskListRole]),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::put('/taskLists/{taskListKey}/tasks/{taskId}/assignee', [SetTaskAssignee::class, '__invoke'])->middleware([
    CheckPermission::partOf('task', onlyFor: [Relationship::TaskListRole]),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::PersonDoesNotWorkTaskList),
    RequireIfMatch::of('taskId'),
]);
Route::delete('/taskLists/{taskListKey}/tasks/{taskId}/assignee', [ClearTaskAssignee::class, '__invoke'])->middleware([
    CheckPermission::partOf('task', onlyFor: [Relationship::TaskListRole]),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('taskId'),
]);
Route::post('/taskLists/{taskListKey}/tasks/{taskId}/resolve', [ResolveTask::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::TaskListRole]),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::TaskLeavesByFact),
    SetResponseStatus::using(204),
    RequireIfMatch::of('taskId'),
]);
Route::post('/taskLists/{taskListKey}/tasks/{taskId}/notes', [AddTaskNote::class, '__invoke'])->middleware([
    CheckPermission::partOf('task', onlyFor: [Relationship::TaskListRole]),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    KeepIdempotency::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
