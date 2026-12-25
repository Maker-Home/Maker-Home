<?php

/*
 * The operations of the search tag (ADM-13): every group's first lines at once, one group's lines, a
 * result's neighbors among them, how search stands for an admin, and ordering the copy rebuilt.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Search\ListSearchResults;
use App\Http\Controllers\Api\Search\ReadSearchNeighbors;
use App\Http\Controllers\Api\Search\ReadSearchState;
use App\Http\Controllers\Api\Search\SearchRecords;
use App\Http\Controllers\Api\Search\StartSearchRebuild;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use Illuminate\Support\Facades\Route;

// A caller's own search, which `own` gives a person and a grant gives a key: each line is then read as its record's own operation reads it.
$searchSteps = [
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::Unavailable),
];
$ownSearch = [CheckPermission::byPath(resource: 'search', alsoFor: [Relationship::Own], ownRecords: true), ...$searchSteps];

Route::get('/search', [SearchRecords::class, '__invoke'])->middleware([CheckPermission::byPath(alsoFor: [Relationship::Own], ownRecords: true), ...$searchSteps]);
Route::get('/searchGroups/{searchGroupKey}/results', [ListSearchResults::class, '__invoke'])->middleware($ownSearch);
// A result's neighbors among the same lines, read as they are, so a record's page can step through a search (ADM-1).
Route::get('/searchGroups/{searchGroupKey}/results/{resultId}/neighbors', [ReadSearchNeighbors::class, '__invoke'])->middleware($ownSearch);
Route::get('/searchState', [ReadSearchState::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/searchState/rebuild', [StartSearchRebuild::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::Unavailable, RefusalCode::SearchRunInProgress),
    SetResponseStatus::using(202),
    RequireIfMatch::none(NoIfMatch::SafeToRepeat),
]);
