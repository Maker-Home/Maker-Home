<?php

/*
 * The member's Items page (docs/design.md POR-6, SVC-2, SVC-8, W-20): what they hold and what they can
 * take; the page that takes one on a term, with the price shown before the press; the press that takes it;
 * saving a card first where none is saved, by the checkout page under /checkout (routes/web/checkout.php),
 * which comes back to the page that takes it; the page that says what came of the charge; and ending one.
 * Every route passes the sign-in door. App\Providers\PortalItemsServiceProvider adds the page to the
 * member's menu.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\Items\EndItem;
use App\Http\Controllers\Portal\Items\SaveCardForItem;
use App\Http\Controllers\Portal\Items\ShowItemCharge;
use App\Http\Controllers\Portal\Items\ShowItems;
use App\Http\Controllers\Portal\Items\ShowTakeItem;
use App\Http\Controllers\Portal\Items\TakeItem;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22}';
$term = ['itemId' => $id, 'itemPriceId' => $id];

Route::prefix('portal/services')->middleware(RequireSignIn::ALIAS)->name('portal.items')->group(function () use ($id, $term): void {
    Route::get('/', ShowItems::class);
    Route::get('/charges/{chargeId}', ShowItemCharge::class)->where('chargeId', $id)->name('.charge');
    Route::put('/holdings/{recurringItemId}/ending', EndItem::class)->where('recurringItemId', $id)->name('.end');
    Route::get('/{itemId}/terms/{itemPriceId}', ShowTakeItem::class)->where($term)->name('.take');
    Route::post('/{itemId}/terms/{itemPriceId}/holdings', TakeItem::class)->where($term)->name('.takeIt');
    Route::post('/{itemId}/terms/{itemPriceId}/methodSaves', SaveCardForItem::class)->where($term)->name('.saveMethod');
});
