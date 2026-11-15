<?php

/*
 * The operations of the search tag (docs/design.md ADM-13, D212): every group's first lines at once, and
 * one group's lines. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\FreshProof;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\Search\ListSearchGroups;
use App\Http\Controllers\Api\Search\ListSearchLines;
use App\Http\Middleware\CheckFreshProof;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use Illuminate\Support\Facades\Route;

// A person's own search, which `own` alone gives: each line is then read as its record's own operation reads it.
$ownSearch = [
    CheckPermission::ownRecords(Permission::SystemSearchOwn),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckFreshProof::using(FreshProof::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::Unavailable),
];

Route::get('/searchGroups', [ListSearchGroups::class, '__invoke'])->middleware($ownSearch);
Route::get('/searchGroups/{searchGroupKey}/lines', [ListSearchLines::class, '__invoke'])->middleware($ownSearch);
