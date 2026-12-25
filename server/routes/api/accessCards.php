<?php

/*
 * The operations of the access cards tag (ACC-6, ACC-18, SEC-10, SEC-59): a person's access cards, listed
 * without their numbers, assigned one at a time behind a recent reauthentication, replaced in the same
 * step, and unassigned one by one.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\AccessCards\AssignAccessCard;
use App\Http\Controllers\Api\AccessCards\ListAccessCards;
use App\Http\Controllers\Api\AccessCards\UnassignAccessCard;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use Illuminate\Support\Facades\Route;

// A person the caller does not reach by the view of people or a relationship is answered not found, as an id that names nobody (SEC-10).
Route::get('/people/{personId}/accessCards', [ListAccessCards::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Own], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// No idempotency key: the store of kept answers fingerprints a request's body with a plain hash, and a
// card's number is short. A repeat for the same person answers the card as it stands.
Route::post('/people/{personId}/accessCards', [AssignAccessCard::class, '__invoke'])->middleware([
    CheckPermission::byPath(addressesPerson: []),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::Recent),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::AccessCardTaken, RefusalCode::SignInNotSetUp, RefusalCode::UnknownReference, RefusalCode::Unavailable),
    SetResponseStatus::using(201),
    KeepIdempotency::class,
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// Only a caller unassigning another person's card is asked a recent reauthentication: a member unassigns
// their own lost card at any hour.
Route::delete('/people/{personId}/accessCards/{accessCardId}', [UnassignAccessCard::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Own], addressesPerson: []),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::RecentForOthers),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::none(NoIfMatch::SetMember),
]);
