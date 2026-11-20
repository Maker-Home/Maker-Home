<?php

/*
 * The operations of the search tag (docs/design.md ADM-13, D212, R602): every group's first lines at once,
 * one group's lines, a result's neighbors among them, how search stands for an admin, and ordering the
 * copy rebuilt. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Search\ListSearchGroups;
use App\Http\Controllers\Api\Search\ListSearchResults;
use App\Http\Controllers\Api\Search\ReadSearchNeighbors;
use App\Http\Controllers\Api\Search\ReadSearchState;
use App\Http\Controllers\Api\Search\StartSearchRebuild;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

// A caller's own search, which `own` gives a person and a grant gives a key: each line is then read as its record's own operation reads it.
$ownSearch = [
    CheckPermission::ownRecords(Permission::SystemSearchOwn),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::Unavailable),
];

Route::get('/searchGroups', [ListSearchGroups::class, '__invoke'])->middleware($ownSearch);
Route::get('/searchGroups/{searchGroupKey}/results', [ListSearchResults::class, '__invoke'])->middleware($ownSearch);
// A result's neighbors among the same lines, read as they are, so a record's page can step through a search (ADM-1).
Route::get('/searchGroups/{searchGroupKey}/results/{resultId}/neighbors', [ReadSearchNeighbors::class, '__invoke'])->middleware($ownSearch);
Route::get('/searchState', [ReadSearchState::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemSearchView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/searchRebuilds', [StartSearchRebuild::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::SystemSearchManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::Unavailable, RefusalCode::SearchRunInProgress),
    AnswerStatus::using(202),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
