<?php

/*
 * The operations of the directory syncs tag (docs/design.md SLK-4, D96, D288): the chat plugins a directory
 * sync can be made at and the channels they can add and remove people in, and the directory syncs, each of
 * which follows a set of people. Making a
 * channel a directory sync asks a recent reauthentication, since its first run may remove many people. Loaded
 * under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\DirectorySyncs\CreateDirectorySync;
use App\Http\Controllers\Api\DirectorySyncs\ListChatChannels;
use App\Http\Controllers\Api\DirectorySyncs\ListDirectorySyncs;
use App\Http\Controllers\Api\DirectorySyncs\ListDirectorySyncTransports;
use App\Http\Controllers\Api\DirectorySyncs\ReadDirectorySync;
use App\Http\Controllers\Api\DirectorySyncs\RemoveDirectorySync;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

$admin = static fn (Permission $permission, Reauthentication $reauthentication = Reauthentication::None): array => [
    CheckPermission::using($permission),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using($reauthentication),
    CheckScope::using(TokenScope::Everything),
];

Route::get('/chatChannels', [ListChatChannels::class, '__invoke'])->middleware([
    ...$admin(Permission::MessagesDirectorySyncManage),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::Unavailable),
]);
Route::get('/directorySyncTransports', [ListDirectorySyncTransports::class, '__invoke'])->middleware($admin(Permission::MessagesDirectorySyncView));
Route::get('/directorySyncs', [ListDirectorySyncs::class, '__invoke'])->middleware($admin(Permission::MessagesDirectorySyncView));
Route::post('/directorySyncs', [CreateDirectorySync::class, '__invoke'])->middleware([
    ...$admin(Permission::MessagesDirectorySyncManage, Reauthentication::Recent),
    DeclareRefusals::using(
        RefusalCode::UnknownReference,
        RefusalCode::ChatTransportOff,
        RefusalCode::ChannelNotSyncable,
        RefusalCode::ChannelAlreadySynced,
        RefusalCode::ChannelNameTaken,
        RefusalCode::Unavailable,
    ),
    KeepIdempotency::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/directorySyncs/{directorySyncId}', [ReadDirectorySync::class, '__invoke'])->middleware($admin(Permission::MessagesDirectorySyncView));
Route::delete('/directorySyncs/{directorySyncId}', [RemoveDirectorySync::class, '__invoke'])->middleware([...$admin(Permission::MessagesDirectorySyncManage), RequireIfMatch::of('directorySyncId')]);
