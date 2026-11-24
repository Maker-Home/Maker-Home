<?php

/*
 * The operations of the app data tag (docs/design.md API-27): what an app keeps about a person, one JSON
 * object for one app and one person, read and changed by that person alone, through that app or through a
 * personal token. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\AppData\ChangeAppData;
use App\Http\Controllers\Api\AppData\ReadAppData;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

$own = [
    CheckPermission::byPath(onlyFor: [Relationship::Own]),
    RateLimit::using(RateLimitClass::SignedInMember),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
];

Route::get('/people/{personId}/appData/{clientId}', [ReadAppData::class, '__invoke'])->middleware($own);
// Each property is set or removed by its name, and depends on nothing the app was shown.
Route::patch('/people/{personId}/appData/{clientId}', [ChangeAppData::class, '__invoke'])->middleware([...$own, RequireIfMatch::none(NoIfMatch::SetMember)]);
