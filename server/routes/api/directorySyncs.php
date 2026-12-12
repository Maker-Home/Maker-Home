<?php

/*
 * The operations of the directory syncs tag (docs/design.md SLK-4, D96, D288): the chat plugins a directory
 * sync can be made at and the channels they can add and remove people in, and the directory syncs, each of
 * which follows a set of people. Making a
 * channel a directory sync, or changing the set one follows, asks a recent reauthentication, since the next run
 * may remove many people. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\DirectorySyncs\ChangeDirectorySync;
use App\Http\Controllers\Api\DirectorySyncs\CreateDirectorySync;
use App\Http\Controllers\Api\DirectorySyncs\ListChatChannels;
use App\Http\Controllers\Api\DirectorySyncs\ListDirectorySyncs;
use App\Http\Controllers\Api\DirectorySyncs\ListDirectorySyncTransports;
use App\Http\Controllers\Api\DirectorySyncs\ReadDirectorySync;
use App\Http\Controllers\Api\DirectorySyncs\ReadDirectorySyncNeighbors;
use App\Http\Controllers\Api\DirectorySyncs\RemoveDirectorySync;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use Illuminate\Support\Facades\Route;

$admin = static fn (string $permission, Reauthentication $reauthentication = Reauthentication::None): array => [
    $permission,
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using($reauthentication),
    CheckScope::using(TokenScope::Everything),
];

Route::get('/chatChannels', [ListChatChannels::class, '__invoke'])->middleware([
    ...$admin(CheckPermission::byPath()),
    DeclareRefusals::using(RefusalCode::Unavailable),
]);
Route::get('/directorySyncTransports', [ListDirectorySyncTransports::class, '__invoke'])->middleware($admin(CheckPermission::byPath(resource: 'directorySync')));
Route::get('/directorySyncs', [ListDirectorySyncs::class, '__invoke'])->middleware($admin(CheckPermission::byPath()));
Route::post('/directorySyncs', [CreateDirectorySync::class, '__invoke'])->middleware([
    ...$admin(CheckPermission::byPath(), Reauthentication::Recent),
    DeclareRefusals::using(
        RefusalCode::UnknownReference,
        RefusalCode::ChatTransportOff,
        RefusalCode::ChannelNotSyncable,
        RefusalCode::ChannelAlreadySynced,
        RefusalCode::ChannelNameTaken,
        RefusalCode::Unavailable,
    ),
    KeepIdempotency::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/directorySyncs/{directorySyncId}', [ReadDirectorySync::class, '__invoke'])->middleware($admin(CheckPermission::byPath()));
Route::get('/directorySyncs/{directorySyncId}/neighbors', [ReadDirectorySyncNeighbors::class, '__invoke'])->middleware($admin(CheckPermission::byPath(resource: 'directorySync')));
Route::patch('/directorySyncs/{directorySyncId}', [ChangeDirectorySync::class, '__invoke'])->middleware([
    ...$admin(CheckPermission::byPath(), Reauthentication::Recent),
    DeclareRefusals::using(RefusalCode::UnknownReference),
    RequireIfMatch::of('directorySyncId'),
]);
Route::delete('/directorySyncs/{directorySyncId}', [RemoveDirectorySync::class, '__invoke'])->middleware([...$admin(CheckPermission::byPath()), RequireIfMatch::of('directorySyncId')]);
