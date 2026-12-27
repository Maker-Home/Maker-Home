<?php

/*
 * The operations of the items tag (SVC-1 to SVC-3, SVC-12, POR-20, PAY-18): extra items with the terms
 * each is offered on and how many units are free, which anyone may read, their pictures, their numbered
 * units and a unit found empty, an item's place in the list and a unit's in its item's, and a purchase of
 * one that anyone may take, paid with a card entered.
 */

declare(strict_types=1);

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Contract\NoIfMatch;
use App\Http\Controllers\Api\Items\AddItemPicture;
use App\Http\Controllers\Api\Items\AddItemUnit;
use App\Http\Controllers\Api\Items\ChangeItem;
use App\Http\Controllers\Api\Items\ChangeItemUnit;
use App\Http\Controllers\Api\Items\ConfirmUnitEmpty;
use App\Http\Controllers\Api\Items\CreateItem;
use App\Http\Controllers\Api\Items\ListItemPrices;
use App\Http\Controllers\Api\Items\ListItems;
use App\Http\Controllers\Api\Items\ListItemUnits;
use App\Http\Controllers\Api\Items\ReadItem;
use App\Http\Controllers\Api\Items\ReadItemNeighbors;
use App\Http\Controllers\Api\Items\ReadItemPicture;
use App\Http\Controllers\Api\Items\ReadItemUnit;
use App\Http\Controllers\Api\Items\ReadItemUnitNeighbors;
use App\Http\Controllers\Api\Items\RemoveItemPicture;
use App\Http\Controllers\Api\Items\RetireItemUnit;
use App\Http\Controllers\Api\Purchases\StartItemPurchase;
use App\Http\Middleware\AlsoAsks;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Middleware\SetResponseStatus;
use Illuminate\Support\Facades\Route;

Route::get('/items', [ListItems::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
]);
Route::post('/items', [CreateItem::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    SetResponseStatus::using(201),
    DeclareRefusals::using(RefusalCode::UnknownReference),
    // A new item sent twice with one key, as the page that makes one sends it, is made once (API-4).
    KeepIdempotency::class,
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/items/{itemId}', [ReadItem::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('members.item.edit'),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::PermissionMissing),
]);
// An item's place in the list of the Store, read as the list is: anyone steps through the items offered that the
// Store shows, and a caller who may manage items through every one; an item not offered is refused as reading it
// is (ADM-1).
Route::get('/items/{itemId}/neighbors', [ReadItemNeighbors::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('members.item.edit'),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::PermissionMissing),
]);
Route::patch('/items/{itemId}', [ChangeItem::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnknownReference),
    RequireIfMatch::of('itemId'),
]);
// An item's pictures (SVC-1, POR-20, SEC-17): added and removed by an admin, and read by anyone, since a
// picture is public whether its item is offered or not.
Route::post('/items/{itemId}/pictures', [AddItemPicture::class, '__invoke'])->middleware([
    CheckPermission::partOf('item'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::FileRefused, RefusalCode::ItemPictureLimitReached, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A picture sent twice by an admin's hand is added once (API-4).
    RequireIdempotencyKey::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::get('/items/{itemId}/pictures/{itemPictureId}', [ReadItemPicture::class, '__invoke'])->middleware([
    CheckPermission::public(),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::Unavailable),
]);
Route::delete('/items/{itemId}/pictures/{itemPictureId}', [RemoveItemPicture::class, '__invoke'])->middleware([
    CheckPermission::partOf('item'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    // A picture taken from the item's set of pictures is a row taken from a set, which takes no tag (API-26).
    RequireIfMatch::none(NoIfMatch::SetMember),
]);
// Buying an item anyone may take, with a card entered (POR-20, PAY-18). Public: a visitor with no record
// calls it, and a person signed in buys as themselves. An item not offered is refused as its read refuses it,
// and any other item not bought so is answered as one that does not exist; the email typed is counted by the operation, under the count every mail to a typed address
// shares (SEC-14). A visitor's recurring price with an address on file is refused accountExists, as joining refuses one
// (MEM-4), written as a refused credential and counted as a failure of the class.
Route::post('/items/{itemId}/purchases', [StartItemPurchase::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('members.item.edit'),
    RateLimit::using(RateLimitClass::PublicWriting),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::NotFound, RefusalCode::PermissionMissing, RefusalCode::UnknownReference, RefusalCode::AccountExists, RefusalCode::PaymentUnderWay, RefusalCode::OverLimit, RefusalCode::PriceUnavailable, RefusalCode::CurrencyRefused),
    KeepIdempotency::class,
    SetResponseStatus::using(201),
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
// An item's prices a page at a time: its read gives those offered now, and a price taken off is read here.
Route::get('/items/{itemId}/prices', [ListItemPrices::class, '__invoke'])->middleware([
    CheckPermission::public(), AlsoAsks::using('members.item.edit'),
    RateLimit::using(RateLimitClass::PublicReading),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::none(),
    DeclareRefusals::using(RefusalCode::PermissionMissing),
]);
Route::get('/items/{itemId}/units', [ListItemUnits::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'itemUnit'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
// A unit's place in the list of its item's units, read as the list is, under its permission: a unit of another
// item is refused as an id that names nothing is. The list takes no filter (ADM-1).
Route::get('/items/{itemId}/units/{itemUnitId}/neighbors', [ReadItemUnitNeighbors::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'itemUnit'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
Route::post('/items/{itemId}/units', [AddItemUnit::class, '__invoke'])->middleware([
    CheckPermission::byPath(resource: 'itemUnit'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::ItemNotNumbered, RefusalCode::UnitNumberTaken),
    SetResponseStatus::using(201),
    KeepIdempotency::class,
    RequireIfMatch::none(NoIfMatch::MakesRecord),
]);
Route::patch('/itemUnits/{itemUnitId}', [ChangeItemUnit::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnitNumberTaken),
    RequireIfMatch::of('itemUnitId'),
]);
Route::delete('/itemUnits/{itemUnitId}', [RetireItemUnit::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnitHeld),
    RequireIfMatch::of('itemUnitId'),
]);
Route::post('/itemUnits/{itemUnitId}/confirmEmpty', [ConfirmUnitEmpty::class, '__invoke'])->middleware([
    CheckPermission::byPath(action: 'edit'),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
    DeclareRefusals::using(RefusalCode::UnitNotHeld, RefusalCode::RecurringItemStillRuns, RefusalCode::Unavailable),
    KeepIdempotency::class,
    // A repeat sent without a key would be refused, where the first was taken, as a unit held by nobody.
    RequireIdempotencyKey::class,
    RequireIfMatch::of('itemUnitId'),
]);
Route::get('/itemUnits/{itemUnitId}', [ReadItemUnit::class, '__invoke'])->middleware([
    CheckPermission::byPath(),
    RateLimit::using(RateLimitClass::Admin),
    CheckReauthentication::using(Reauthentication::None),
    CheckScope::using(TokenScope::Everything),
]);
