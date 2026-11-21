<?php

/*
 * The operations of the channels tag (docs/design.md SLK-4, D96, D288): the channels the chat plugins can
 * add and remove people in, and the automatic channels, each of which follows a set of people. Making a
 * channel automatic asks a recent reauthentication, since its first run may remove many people. Loaded
 * under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Channels\CreateAutomaticChannel;
use App\Http\Controllers\Api\Channels\DeleteAutomaticChannel;
use App\Http\Controllers\Api\Channels\ListAutomaticChannels;
use App\Http\Controllers\Api\Channels\ListChatChannels;
use App\Http\Controllers\Api\Channels\ReadAutomaticChannel;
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
    ...$admin(Permission::MessagesChannelManage),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::Unavailable),
]);
Route::get('/automaticChannels', [ListAutomaticChannels::class, '__invoke'])->middleware($admin(Permission::MessagesChannelView));
Route::post('/automaticChannels', [CreateAutomaticChannel::class, '__invoke'])->middleware([
    ...$admin(Permission::MessagesChannelManage, Reauthentication::Recent),
    DeclareRefusals::using(
        RefusalCode::UnknownReference,
        RefusalCode::ChatTransportOff,
        RefusalCode::NoWorkingChannel,
        RefusalCode::ChannelAlreadyAutomatic,
        RefusalCode::ChannelNameTaken,
        RefusalCode::Unavailable,
    ),
    KeepIdempotency::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/automaticChannels/{automaticChannelId}', [ReadAutomaticChannel::class, '__invoke'])->middleware($admin(Permission::MessagesChannelView));
Route::delete('/automaticChannels/{automaticChannelId}', [DeleteAutomaticChannel::class, '__invoke'])->middleware([...$admin(Permission::MessagesChannelManage), RequireIfMatch::of('automaticChannelId')]);
