<?php

/*
 * The operations of the links tag (docs/design.md API-19, SEC-32): a single-purpose link's secret
 * exchanged for a token of its type's scope, and that token ended by its holder. Loaded under /api/v1 in
 * the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Http\Controllers\Api\Links\EndLinkSession;
use App\Http\Controllers\Api\Links\ExchangeSinglePurposeLink;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use Illuminate\Support\Facades\Route;

Route::post('/linkSessions', [ExchangeSinglePurposeLink::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicWriting),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::LinkRefused),
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);

// The token in use, of any type of link: the caller's own session, so the path names no record.
Route::delete('/linkSessions/current', [EndLinkSession::class, '__invoke'])->middleware([
    CheckPermission::byPath(onlyFor: [Relationship::ScopeSubject], ownRecords: true),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(...array_map(static fn (SinglePurposeLinkType $type): TokenScope => $type->scope(), SinglePurposeLinkType::cases())),
    RequireIfMatch::none(NoIfMatch::NamesNoRecord),
]);
