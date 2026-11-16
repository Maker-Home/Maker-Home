<?php

/*
 * The operations of the mailingLists tag (docs/design.md MSG-3, MSG-5, MSG-11, MIG-25, SEC-14): the lists
 * the public may ask to join and the asking; confirming a sign-up and managing an address's subscriptions,
 * each from a link sent to the address, whose token may name no person; a mail application's one-click
 * unsubscribe; a person's own subscriptions; and the lists themselves, their members and the sets a
 * computed list may be, for the admins who keep them. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\MailingLists\ChangeAddressSubscriptions;
use App\Http\Controllers\Api\MailingLists\ChangeMailingList;
use App\Http\Controllers\Api\MailingLists\ChangePersonSubscription;
use App\Http\Controllers\Api\MailingLists\ConfirmListSubscription;
use App\Http\Controllers\Api\MailingLists\CreateMailingList;
use App\Http\Controllers\Api\MailingLists\ListAddressSubscriptions;
use App\Http\Controllers\Api\MailingLists\ListMailingListMembers;
use App\Http\Controllers\Api\MailingLists\ListMailingLists;
use App\Http\Controllers\Api\MailingLists\ListPeopleSets;
use App\Http\Controllers\Api\MailingLists\ListPersonSubscriptions;
use App\Http\Controllers\Api\MailingLists\ListPublicMailingLists;
use App\Http\Controllers\Api\MailingLists\ReadMailingList;
use App\Http\Controllers\Api\MailingLists\RequestListSubscription;
use App\Http\Controllers\Api\MailingLists\UnsubscribeOneClick;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\CountTarget;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
use Illuminate\Support\Facades\Route;

$personal = [TokenScope::Everything, TokenScope::PersonalToken];
$view = [
    CheckPermission::using(Permission::MessagesListView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
];
$manage = [
    CheckPermission::using(Permission::MessagesListManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
];

Route::get('/publicMailingLists', [ListPublicMailingLists::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
// Counted by the address typed too, under the one count every email to a typed address shares (SEC-14).
Route::post('/publicMailingLists/{mailingListId}/subscriptionRequests', [RequestListSubscription::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicWriting),
    CountTarget::typedAddress('address'),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    KeepIdempotency::class,
    RequireIdempotencyKey::class,
    AnswerStatus::using(202),
]);

// The presses on the pages the two links open, with the link's token, which reaches its own record alone.
Route::post('/listSubscriptionConfirmations', [ConfirmListSubscription::class, '__invoke'])->middleware([
    CheckPermission::ownRecords(Permission::MessagesSubscriptionOwn),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::ConfirmSubscriptionLink),
    DeclareRefusals::using(RefusalCode::NotFound),
]);
Route::get('/addressSubscriptions', [ListAddressSubscriptions::class, '__invoke'])->middleware([
    CheckPermission::ownRecords(Permission::MessagesSubscriptionOwn),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::SubscriptionsLink),
    DeclareRefusals::using(RefusalCode::NotFound),
]);
Route::put('/addressSubscriptions', [ChangeAddressSubscriptions::class, '__invoke'])->middleware([
    CheckPermission::ownRecords(Permission::MessagesSubscriptionOwn),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::SubscriptionsLink),
    DeclareRefusals::using(RefusalCode::InChargeElsewhere, RefusalCode::NotFound, RefusalCode::UnknownReference),
]);
// A mail application sends a form and no key; the secret is in the query, which no log writes (LOG-3).
Route::post('/oneClickUnsubscribes', [UnsubscribeOneClick::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicWriting),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::LinkRefused),
]);

// A person whose name the caller may not see is answered not found, as an id that names nobody (R129).
Route::get('/people/{personId}/listSubscriptions', [ListPersonSubscriptions::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MessagesSubscriptionOwn),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(...$personal),
]);
Route::put('/people/{personId}/listSubscriptions/{mailingListId}', [ChangePersonSubscription::class, '__invoke'])->middleware([
    CheckPermission::namingPerson(Permission::MessagesSubscriptionOwn),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(...$personal),
    DeclareRefusals::using(RefusalCode::ChannelNeeded, RefusalCode::InChargeElsewhere),
]);

Route::get('/mailingLists', [ListMailingLists::class, '__invoke'])->middleware($view);
Route::post('/mailingLists', [CreateMailingList::class, '__invoke'])->middleware([
    ...$manage,
    DeclareRefusals::using(RefusalCode::UnknownReference),
    KeepIdempotency::class,
    // A record made by an admin's hand is made once, however often the call is sent.
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
]);
Route::get('/mailingLists/{mailingListId}', [ReadMailingList::class, '__invoke'])->middleware($view);
Route::patch('/mailingLists/{mailingListId}', [ChangeMailingList::class, '__invoke'])->middleware([
    ...$manage,
    DeclareRefusals::using(RefusalCode::InChargeElsewhere),
]);
Route::get('/mailingLists/{mailingListId}/members', [ListMailingListMembers::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MessagesListViewMembers),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/peopleSets', [ListPeopleSets::class, '__invoke'])->middleware($view);
