<?php

/*
 * The operations of the mailingLists tag (MSG-3, MSG-5, MSG-11, MIG-25, SEC-14, API-25): the one list of
 * the lists, which answers each caller what they may see, and the public's asking to join one; confirming
 * a sign-up and managing an address's subscriptions, each from a link sent to the address, whose token may
 * name no person; a mail application's one-click unsubscribe; a person's own subscriptions; and the lists
 * themselves, their members and the sets a computed list may be, for the admins who keep them.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\MailingLists\ChangeMailingList;
use App\Http\Controllers\Api\MailingLists\ConfirmListSubscription;
use App\Http\Controllers\Api\MailingLists\CreateMailingList;
use App\Http\Controllers\Api\MailingLists\ListAddressSubscriptions;
use App\Http\Controllers\Api\MailingLists\ListMailingListMembers;
use App\Http\Controllers\Api\MailingLists\ListMailingLists;
use App\Http\Controllers\Api\MailingLists\ListPeopleSets;
use App\Http\Controllers\Api\MailingLists\ListPersonMailingListSubscriptions;
use App\Http\Controllers\Api\MailingLists\ReadMailingList;
use App\Http\Controllers\Api\MailingLists\ReadMailingListNeighbors;
use App\Http\Controllers\Api\MailingLists\RetireMailingList;
use App\Http\Controllers\Api\MailingLists\SetAddressSubscriptions;
use App\Http\Controllers\Api\MailingLists\SetPersonMailingListSubscription;
use App\Http\Controllers\Api\MailingLists\SubscribeToMailingList;
use App\Http\Controllers\Api\MailingLists\UnsubscribeOneClick;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\CountTarget;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use App\Support\Api\Caller;
use App\Support\Api\RefusalResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

$personal = [TokenScope::Everything];
$view = static fn (string $permission): array => [
    $permission,
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
];
$manage = [
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
];

// Anyone may call it: a caller who reads every list is given every list whole, and anyone else the lists that take a sign-up.
// The retired lists alone are refused to anyone else, naming the permission that views the lists.
Route::get('/mailingLists', [ListMailingLists::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    AlsoAsks::using('messages.mailingList.view', 'messages.mailingList.edit'),
    DeclareRefusals::using(RefusalCode::PermissionMissing),
]);
// Counted by the address typed too, under the one count every email to a typed address shares (SEC-14).
Route::post('/mailingLists/{mailingListId}/subscribe', [SubscribeToMailingList::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicWriting),
    CountTarget::typedAddress('address'),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    KeepIdempotency::class,
    RequireIdempotencyKey::class,
    SetResponseStatus::using(202),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);

// The presses on the pages the two links open, with the link's token, which reaches its own record alone.
Route::post('/addressSubscriptions/confirm', [ConfirmListSubscription::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::Own, Relationship::ScopeSubject], ownRecords: true),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::ConfirmSubscriptionLink),
    DeclareRefusals::using(RefusalCode::NotFound),
    RequireIfMatch::none(NoIfMatch::NamesNoRecord),
]);
Route::get('/addressSubscriptions', [ListAddressSubscriptions::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::Own, Relationship::ScopeSubject], ownRecords: true),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::SubscriptionsLink),
    DeclareRefusals::using(RefusalCode::NotFound),
]);
Route::put('/addressSubscriptions', [SetAddressSubscriptions::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::Own, Relationship::ScopeSubject], ownRecords: true),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::SubscriptionsLink),
    DeclareRefusals::using(RefusalCode::InChargeElsewhere, RefusalCode::NotFound, RefusalCode::UnknownReference),
    // The whole choice of an address's lists is set at once by its one owner, so the last write wins (API-26).
    RequireIfMatch::none(NoIfMatch::LastWriteWins),
    SetResponseStatus::using(204),
]);
// A mail application sends a form and no key; the secret is in the query, which no log writes (LOG-3).
Route::post('/addressSubscriptions/unsubscribe', [UnsubscribeOneClick::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicWriting),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::LinkRefused),
    RequireIfMatch::none(NoIfMatch::NamesNoRecord),
]);

// A person the caller does not reach by the view of people or a relationship is refused, as an id that names nobody is (SEC-10).
Route::get('/people/{personId}/mailingListSubscriptions', [ListPersonMailingListSubscriptions::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::Own, Relationship::ScopeSubject], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(...$personal),
]);
Route::put('/people/{personId}/mailingListSubscriptions/{mailingListId}', [SetPersonMailingListSubscription::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::Own, Relationship::ScopeSubject], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(...$personal),
    DeclareRefusals::using(RefusalCode::ChannelNeeded, RefusalCode::InChargeElsewhere),
    RequireIfMatch::none(NoIfMatch::SetMember),
]);

Route::post('/mailingLists', [CreateMailingList::class, '__invoke'])->middleware([
    ...$manage,
    DeclareRefusals::using(RefusalCode::UnknownReference),
    KeepIdempotency::class,
    // A record made by an admin's hand is made once, however often the call is sent.
    RequireIdempotencyKey::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/mailingLists/{mailingListId}', [ReadMailingList::class, '__invoke'])->middleware($view(CheckPermission::byPath()));
// A list's place in the list of mailing lists, read as the list is: anyone steps through the lists the list gives
// them, and a list outside the caller's sight is refused as reading it is (ADM-1). An id that names no list is
// answered as reading it answers it.
Route::get('/mailingLists/{mailingListId}/neighbors', [ReadMailingListNeighbors::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    AlsoAsks::using('messages.mailingList.view', 'messages.mailingList.edit'),
    DeclareRefusals::using(RefusalCode::PermissionMissing),
])->missing(static fn (Request $request): Response => new RefusalResponse(app(ReadMailingListNeighbors::class)->unknownId(Caller::of($request))));
Route::patch('/mailingLists/{mailingListId}', [ChangeMailingList::class, '__invoke'])->middleware([
    ...$manage,
    DeclareRefusals::using(RefusalCode::InChargeElsewhere),
    RequireIfMatch::of('mailingListId'),
]);
Route::delete('/mailingLists/{mailingListId}', [RetireMailingList::class, '__invoke'])->middleware([
    ...$manage,
    DeclareRefusals::using(RefusalCode::InChargeElsewhere),
    RequireIfMatch::of('mailingListId'),
]);
Route::get('/mailingLists/{mailingListId}/members', [ListMailingListMembers::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'mailingListMember'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::get('/peopleSets', [ListPeopleSets::class, '__invoke'])->middleware($view(CheckPermission::byPath()));
