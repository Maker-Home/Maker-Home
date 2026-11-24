<?php

/*
 * The operations of the search tag (docs/design.md ADM-13, D212, R602): every group's first lines at once,
 * one group's lines, a result's neighbors among them, how search stands for an admin, and ordering the
 * copy rebuilt. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Enums\Permissions\BuiltInHolder;
use App\Http\Controllers\Api\Search\ListSearchGroups;
use App\Http\Controllers\Api\Search\ListSearchResults;
use App\Http\Controllers\Api\Search\ReadSearchNeighbors;
use App\Http\Controllers\Api\Search\ReadSearchState;
use App\Http\Controllers\Api\Search\StartSearchRebuild;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

// A caller's own search, which `own` gives a person and a grant gives a key: each line is then read as its record's own operation reads it.
$ownSearch = static fn (string $permission): array => [
    $permission,
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::Unavailable),
];

Route::get('/searchGroups', [ListSearchGroups::class, '__invoke'])->middleware($ownSearch(CheckPermission::byPath(resource: 'search', alsoFor: [BuiltInHolder::SignedIn])));
Route::get('/searchGroups/{searchGroupKey}/results', [ListSearchResults::class, '__invoke'])->middleware([...$ownSearch(CheckPermission::byPath(resource: 'search', alsoFor: [Relationship::Own])), AlsoAsks::using('members.plan.view', 'system.pluginSetting.view', 'messages.document.view', AlsoAsks::builtIn('messages.document.mine.view', Relationship::Audience))]);
// A result's neighbors among the same lines, read as they are, so a record's page can step through a search (ADM-1).
Route::get('/searchGroups/{searchGroupKey}/results/{resultId}/neighbors', [ReadSearchNeighbors::class, '__invoke'])->middleware($ownSearch(CheckPermission::byPath(resource: 'search', alsoFor: [Relationship::Own])));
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
    AnswerStatus::using(202),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
