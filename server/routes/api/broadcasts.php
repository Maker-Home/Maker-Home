<?php

/*
 * The operations of the broadcasts tag (MSG-4, MSG-5, MSG-7, MSG-9): an admin's message to mailing lists,
 * by email, by text and to destinations; its preview and its test; its one send, set now or for a set
 * time, moved or canceled; and what came of it. Sending asks the permission to send for every list of the
 * broadcast, which the step for records asks of the broadcast the path names, so a holding limited to one
 * list sends to that list alone. A broadcast that sends an announcement is read here, and changed, sent,
 * canceled and kept only through the announcement (MSG-12).
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Broadcasts\CancelBroadcastSend;
use App\Http\Controllers\Api\Broadcasts\ChangeBroadcast;
use App\Http\Controllers\Api\Broadcasts\CreateBroadcast;
use App\Http\Controllers\Api\Broadcasts\ListBroadcastMailingLists;
use App\Http\Controllers\Api\Broadcasts\ListBroadcasts;
use App\Http\Controllers\Api\Broadcasts\PreviewBroadcast;
use App\Http\Controllers\Api\Broadcasts\ReadBroadcast;
use App\Http\Controllers\Api\Broadcasts\ReadBroadcastNeighbors;
use App\Http\Controllers\Api\Broadcasts\RemoveBroadcast;
use App\Http\Controllers\Api\Broadcasts\SendBroadcast;
use App\Http\Controllers\Api\Broadcasts\SendBroadcastTest;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use Illuminate\Support\Facades\Route;

$view = [
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
];
$write = [
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
];

Route::get('/broadcasts', [ListBroadcasts::class, '__invoke'])->middleware($view);
Route::post('/broadcasts', [CreateBroadcast::class, '__invoke'])->middleware([
    ...$write,
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A record made by an admin's hand is made once, however often the call is sent.
    RequireIdempotencyKey::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/broadcasts/{broadcastId}', [ReadBroadcast::class, '__invoke'])->middleware($view);
Route::get('/broadcasts/{broadcastId}/mailingLists', [ListBroadcastMailingLists::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'broadcast'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A broadcast's place in the list of broadcasts, read as the list is, under its permission, which is never held
// under a limit (ADM-1).
Route::get('/broadcasts/{broadcastId}/neighbors', [ReadBroadcastNeighbors::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'broadcast'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::patch('/broadcasts/{broadcastId}', [ChangeBroadcast::class, '__invoke'])->middleware([
    ...$write,
    DeclareRefusals::using(RefusalCode::AlreadySent, RefusalCode::BroadcastOfAnnouncement, RefusalCode::UnknownReference),
    RequireIfMatch::of('broadcastId'),
]);
Route::delete('/broadcasts/{broadcastId}', [RemoveBroadcast::class, '__invoke'])->middleware([
    ...$write,
    DeclareRefusals::using(RefusalCode::AlreadySent, RefusalCode::BroadcastOfAnnouncement),
    RequireIfMatch::of('broadcastId'),
]);
// A preview and a test are open to whoever may change the broadcast.
Route::post('/broadcasts/{broadcastId}/preview', [PreviewBroadcast::class, '__invoke'])->middleware([
    CheckPermission::preview('changeBroadcast'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
Route::post('/broadcasts/{broadcastId}/sendTest', [SendBroadcastTest::class, '__invoke'])->middleware([
    CheckPermission::byPath(action: 'edit'), AlsoAsks::using('messages.broadcast.send'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    KeepIdempotency::class,
    DeclareRefusals::using(RefusalCode::ChannelUnsupported, RefusalCode::Unavailable, RefusalCode::UnknownReference),
    SetResponseStatus::using(202),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
Route::post('/broadcasts/{broadcastId}/send', [SendBroadcast::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::AlreadySent, RefusalCode::BroadcastOfAnnouncement, RefusalCode::InChargeElsewhere, RefusalCode::ChannelUnsupported, RefusalCode::SettingsNeeded, RefusalCode::Unavailable),
    SetResponseStatus::using(202),
    RequireIfMatch::of('broadcastId'),
]);
Route::post('/broadcasts/{broadcastId}/cancelSend', [CancelBroadcastSend::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::AlreadySent, RefusalCode::BroadcastOfAnnouncement),
    RequireIfMatch::of('broadcastId'),
]);
