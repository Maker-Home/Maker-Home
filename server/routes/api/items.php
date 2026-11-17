<?php

/*
 * The operations of the items tag (docs/design.md SVC-1 to SVC-3, SVC-12): extra items with the
 * terms each is offered on and how many units are free, which anyone may read, and their numbered units.
 * Loaded under /api/v1 in the api group.
 */

declare(strict_types=1);

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Http\Controllers\Api\Items\AddItemUnit;
use App\Http\Controllers\Api\Items\ChangeItem;
use App\Http\Controllers\Api\Items\ChangeItemUnit;
use App\Http\Controllers\Api\Items\CreateItem;
use App\Http\Controllers\Api\Items\ListItems;
use App\Http\Controllers\Api\Items\ListItemUnits;
use App\Http\Controllers\Api\Items\ReadItem;
use App\Http\Controllers\Api\Items\RetireItemUnit;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use Illuminate\Support\Facades\Route;

Route::get('/items', [ListItems::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
Route::post('/items', [CreateItem::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyItemManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::CurrencyRefused),
    AnswerStatus::using(201),
]);
Route::get('/items/{itemId}', [ReadItem::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
Route::patch('/items/{itemId}', [ChangeItem::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MoneyItemManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::CurrencyRefused),
]);
Route::get('/items/{itemId}/units', [ListItemUnits::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MembersItemUnitView),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/items/{itemId}/units', [AddItemUnit::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MembersItemUnitManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::ItemNotNumbered, RefusalCode::UnitNumberTaken),
    AnswerStatus::using(201),
]);
Route::patch('/itemUnits/{itemUnitId}', [ChangeItemUnit::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MembersItemUnitManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnitNumberTaken),
]);
Route::delete('/itemUnits/{itemUnitId}', [RetireItemUnit::class, '__invoke'])->middleware([
    CheckPermission::using(Permission::MembersItemUnitManage),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnitHeld),
]);
