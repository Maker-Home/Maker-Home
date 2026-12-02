<?php

/*
 * The operations of the text consents tag (docs/design.md MSG-5, MSG-9): a person's consent to texts given, read
 * and withdrawn. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\TextConsents\GiveTextConsent;
use App\Http\Controllers\Api\TextConsents\ReadPersonTextConsent;
use App\Http\Controllers\Api\TextConsents\WithdrawTextConsent;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

Route::get('/people/{personId}/textConsent', [ReadPersonTextConsent::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Own]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::delete('/people/{personId}/textConsent', [WithdrawTextConsent::class, '__invoke'])->middleware([
    CheckPermission::byPath(alsoFor: [Relationship::Own]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    RequireIfMatch::of('textConsent'),
]);
Route::put('/people/{personId}/textConsent', [GiveTextConsent::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::Own, Relationship::ScopeSubject]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    // A hand-over gives no consent to texts: consent is not one of the forms of ADM-10 (SEC-33).
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::PhoneNotConfirmed, RefusalCode::ConsentWordingChanged),
    RequireIfMatch::of('textConsent'),
]);
