<?php

/*
 * The operations of the messages tag (`docs/requirements/messages.md`, NTF-1, NTF-3, MSG-8, MSG-9, SLK-2): the
 * catalogue of notifications with its wording, previews and test sends, each notification on or off for the
 * organization and a group of them turned at once (MIG-42), the record of every message to a
 * person, listed and read with what it said, what a person chose for each notification, confirming their phone number by a texted code (SEC-14), and the message transports a broadcast or
 * an announcement can go by with the destinations a post may go to (MSG-12). Loaded under /api/v1 in
 * the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Messages\AnswerPhoneConfirmation;
use App\Http\Controllers\Api\Messages\BatchChangePersonNotificationPreferences;
use App\Http\Controllers\Api\Messages\BeginPhoneConfirmation;
use App\Http\Controllers\Api\Messages\ChangeNotification;
use App\Http\Controllers\Api\Messages\ChangePersonNotificationPreference;
use App\Http\Controllers\Api\Messages\DisableNotification;
use App\Http\Controllers\Api\Messages\DisableNotificationGroup;
use App\Http\Controllers\Api\Messages\EnableNotification;
use App\Http\Controllers\Api\Messages\EnableNotificationGroup;
use App\Http\Controllers\Api\Messages\ListChatTransports;
use App\Http\Controllers\Api\Messages\ListDestinations;
use App\Http\Controllers\Api\Messages\ListMessages;
use App\Http\Controllers\Api\Messages\ListMessageTransports;
use App\Http\Controllers\Api\Messages\ListNotifications;
use App\Http\Controllers\Api\Messages\ListPersonMessages;
use App\Http\Controllers\Api\Messages\ListPersonNotificationPreferences;
use App\Http\Controllers\Api\Messages\PreviewNotification;
use App\Http\Controllers\Api\Messages\ReadMessage;
use App\Http\Controllers\Api\Messages\ReadNotification;
use App\Http\Controllers\Api\Messages\ReadNotificationNeighbors;
use App\Http\Controllers\Api\Messages\SendNotificationTest;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\CountTarget;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\FirstPartyOnly;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\KeepsOwnTransactions;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use Illuminate\Support\Facades\Route;

Route::get('/notifications', [ListNotifications::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/notifications/{notificationKey}', [ReadNotification::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/notifications/{notificationKey}/neighbors', [ReadNotificationNeighbors::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'notification'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::patch('/notifications/{notificationKey}', [ChangeNotification::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference, RefusalCode::WordingDropsParameter),
    RequireIfMatch::of('notificationKey'),
]);
Route::post('/notifications/{notificationKey}/preview', [PreviewNotification::class, '__invoke'])->middleware([
    CheckPermission::preview('changeNotification'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::WordingDropsParameter),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
Route::post('/notifications/{notificationKey}/sendTest', [SendNotificationTest::class, '__invoke'])->middleware([
    CheckPermission::byPath(action: 'edit'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    KeepIdempotency::class,
    DeclareRefusals::using(RefusalCode::ChannelUnsupported, RefusalCode::Unavailable, RefusalCode::UnknownReference),
    SetResponseStatus::using(202),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
// Each notification on or off for the whole organization, and every notification of a group at once (MIG-42).
Route::post('/notifications/{notificationKey}/enable', [EnableNotification::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('notificationKey'),
]);
Route::post('/notifications/{notificationKey}/disable', [DisableNotification::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('notificationKey'),
]);
Route::post('/notificationGroups/{notificationGroupKey}/enable', [EnableNotificationGroup::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'notification'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
Route::post('/notificationGroups/{notificationGroupKey}/disable', [DisableNotificationGroup::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'notification'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
Route::get('/people/{personId}/messages', [ListPersonMessages::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Own], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// Every message to a person (MSG-8), for whoever may read every person's messages; one person's are listed
// under the person, and a message is read with its text under its own collection.
Route::get('/messages', [ListMessages::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/messages/{messageId}', [ReadMessage::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Own]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/chatTransports', [ListChatTransports::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// The transports a broadcast or an announcement can go by, and the places a post may go to at one. The first
// asks nothing of any outside system; the second asks the transport now, through the plugin guard.
Route::get('/messageTransports', [ListMessageTransports::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/messageTransports/{pluginId}/destinations', [ListDestinations::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'messageTransport'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::Unavailable),
]);
// What a person chose for each notification, and their consent to texts. A person whose details the
// caller may not see is answered not found, as an id that names nobody (R129).
Route::get('/people/{personId}/notificationPreferences', [ListPersonNotificationPreferences::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Own], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::put('/people/{personId}/notificationPreferences/{notificationKey}', [ChangePersonNotificationPreference::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::Own]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::ChannelNeeded, RefusalCode::ConsentNeeded),
    // It replaces the channels chosen, so it takes the tag of the choice as the list of choices gave it.
    RequireIfMatch::of('notificationPreference'),
]);
// Several of a person's choices changed at once, as one press on a group of notifications does: the same
// act as a change of one choice, so it asks that change's permission, and each change carries its own tag.
Route::post('/people/{personId}/notificationPreferences/batchChange', [BatchChangePersonNotificationPreferences::class, '__invoke'])->middleware([
    CheckPermission::byPath(action: 'edit', onlyFor: [Relationship::Own]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::ChannelNeeded, RefusalCode::ConsentNeeded, RefusalCode::ChangedSinceRead),
    RequireIfMatch::none(NoIfMatch::TagsInBody),
]);
// Confirming a person's phone number by a code texted to it, which the person asks for and types back
// themself (SEC-14). The answer carries the code, a secret, so only a first-party frontend calls it, and it
// counts the answer before it checks it, outside any transaction.
Route::post('/people/{personId}/phoneConfirmations', [BeginPhoneConfirmation::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::Own, Relationship::ScopeSubject]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::HandOver),
    CountTarget::pathRecord('personId'),
    KeepIdempotency::class,
    DeclareRefusals::using(RefusalCode::NoPhoneOnRecord, RefusalCode::ChannelUnsupported),
    SetResponseStatus::using(202),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
Route::post('/people/{personId}/phoneConfirmations/answer', [AnswerPhoneConfirmation::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::Own, Relationship::ScopeSubject]), AlsoAsks::using('system.signIn.pass', 'system.callerAddress.state'),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything, TokenScope::HandOver),
    CountTarget::pathRecord('personId'),
    FirstPartyOnly::class,
    KeepsOwnTransactions::class,
    DeclareRefusals::using(RefusalCode::PhoneCodeWrong, RefusalCode::PhoneCodeRanOut),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
