<?php

/*
 * The operations of the messages tag (docs/design.md section 14, NTF-1, MSG-8, SLK-2): the catalogue of
 * notifications with its wording, previews and test sends, the record of a person's messages, and a
 * person's chat accounts. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\FreshProof;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\Messages\ChangeNotification;
use App\Http\Controllers\Api\Messages\ListChatTransports;
use App\Http\Controllers\Api\Messages\ListNotifications;
use App\Http\Controllers\Api\Messages\ListPersonMessages;
use App\Http\Controllers\Api\Messages\PreviewNotification;
use App\Http\Controllers\Api\Messages\ReadNotification;
use App\Http\Controllers\Api\Messages\SendNotificationTest;
use App\Http\Controllers\Api\Messages\TieChatAccount;
use App\Http\Controllers\Api\Messages\UntieChatAccount;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckFreshProof;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use Illuminate\Support\Facades\Route;

Route::get('/notifications', [ListNotifications::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MessagesNotificationView),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/notifications/{notificationKey}', [ReadNotification::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MessagesNotificationView),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::patch('/notifications/{notificationKey}', [ChangeNotification::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MessagesNotificationManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using(FreshProof::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::WordingDropsParameter),
]);
Route::post('/notifications/{notificationKey}/previews', [PreviewNotification::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MessagesNotificationManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::WordingDropsParameter),
]);
Route::post('/notifications/{notificationKey}/tests', [SendNotificationTest::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MessagesNotificationManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(TokenScope::Everything),
    KeepIdempotency::class,
    DeclareRefusals::using(RefusalCode::NoWorkingChannel, RefusalCode::Unavailable),
    AnswerStatus::using(202),
]);
Route::get('/people/{personId}/messages', [ListPersonMessages::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MessagesRecordView),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(TokenScope::Everything, TokenScope::PersonalToken),
]);
Route::get('/chatTransports', [ListChatTransports::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MessagesChatAccountTie),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::put('/people/{personId}/chatAccounts/{pluginId}', [TieChatAccount::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MessagesChatAccountTie),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::ChatAccountTaken, RefusalCode::ChatTransportWindingDown),
]);
Route::delete('/people/{personId}/chatAccounts/{pluginId}', [UntieChatAccount::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MessagesChatAccountTie),
    RateLimit::using(RateLimitClass::Admin),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(TokenScope::Everything),
]);
