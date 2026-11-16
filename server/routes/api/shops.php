<?php

/*
 * The operations of the shops tag (docs/design.md ACC-29, D109, D126): the shops, each a name, that group
 * the tools and areas a shop steward is responsible for. A system admin makes, renames and retires them.
 * Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\Shops\ChangeShop;
use App\Http\Controllers\Api\Shops\CreateShop;
use App\Http\Controllers\Api\Shops\ListShops;
use App\Http\Controllers\Api\Shops\RetireShop;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use Illuminate\Support\Facades\Route;

$manage = [
    CheckPermission::using(Permission::AccessShopManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
];

Route::get('/shops', [ListShops::class, '__invoke'])->middleware([
    CheckPermission::eachRecord(Permission::AccessShopView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/shops', [CreateShop::class, '__invoke'])->middleware([
    ...$manage,
    KeepIdempotency::class,
    AnswerStatus::using(201),
]);
Route::patch('/shops/{shopId}', [ChangeShop::class, '__invoke'])->middleware($manage);
Route::delete('/shops/{shopId}', [RetireShop::class, '__invoke'])->middleware([
    ...$manage,
    DeclareRefusals::using(RefusalCode::StillInUse),
]);
