<?php

/*
 * The member's Services page (docs/design.md POR-6, SVC-2, SVC-8, W-20): what they hold and what they can
 * take; the page that takes one on a term, with the price shown before the press; the press that takes it;
 * saving a card first where none is saved, by the checkout page under /checkout (routes/web/checkout.php),
 * which comes back to the page that takes it; the page that says what came of the charge; and ending one.
 * Every route passes the sign-in door. App\Providers\PortalServicesServiceProvider adds the page to the
 * member's menu.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\Services\EndService;
use App\Http\Controllers\Portal\Services\SaveCardForService;
use App\Http\Controllers\Portal\Services\ShowServiceCharge;
use App\Http\Controllers\Portal\Services\ShowServices;
use App\Http\Controllers\Portal\Services\ShowTakeService;
use App\Http\Controllers\Portal\Services\TakeService;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22}';
$term = ['serviceId' => $id, 'serviceTermId' => $id];

Route::prefix('portal/services')->middleware(RequireSignIn::ALIAS)->name('portal.services')->group(function () use ($id, $term): void {
    Route::get('/', ShowServices::class);
    Route::get('/charges/{chargeId}', ShowServiceCharge::class)->where('chargeId', $id)->name('.charge');
    Route::put('/holdings/{serviceHoldingId}/ending', EndService::class)->where('serviceHoldingId', $id)->name('.end');
    Route::get('/{serviceId}/terms/{serviceTermId}', ShowTakeService::class)->where($term)->name('.take');
    Route::post('/{serviceId}/terms/{serviceTermId}/holdings', TakeService::class)->where($term)->name('.takeIt');
    Route::post('/{serviceId}/terms/{serviceTermId}/methodSaves', SaveCardForService::class)->where($term)->name('.saveMethod');
});
