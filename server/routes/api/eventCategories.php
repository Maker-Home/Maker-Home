<?php

/*
 * The operations of the eventCategories tag (docs/design.md EVT-29): the organization's own categories of
 * event, which anyone may list, each by its id and name, and which the admins who schedule events make,
 * rename and retire. Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\EventCategories\ChangeEventCategory;
use App\Http\Controllers\Api\EventCategories\CreateEventCategory;
use App\Http\Controllers\Api\EventCategories\ListEventCategories;
use App\Http\Controllers\Api\EventCategories\RetireEventCategory;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Middleware\RequireIfMatch;
use Illuminate\Support\Facades\Route;

$manage = [
    CheckPermission::using(Permission::EventsCategoryManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
];

Route::get('/eventCategories', [ListEventCategories::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
Route::post('/eventCategories', [CreateEventCategory::class, '__invoke'])->middleware([
    ...$manage,
    KeepIdempotency::class,
    // A category made by an admin's hand is made once, however often the call is sent (API-4).
    RequireIdempotencyKey::class,
    AnswerStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::patch('/eventCategories/{eventCategoryId}', [ChangeEventCategory::class, '__invoke'])->middleware([...$manage, RequireIfMatch::of('eventCategoryId')]);
Route::delete('/eventCategories/{eventCategoryId}', [RetireEventCategory::class, '__invoke'])->middleware([...$manage, RequireIfMatch::of('eventCategoryId')]);
