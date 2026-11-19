<?php

/*
 * Your pay, on the member's side (docs/design.md INS-7): the signed-in instructor's own pay, which the head
 * of Teaching links to, with the figures of a year, the lines they earned, the classes they taught and the
 * payments made to them; and Ask about this, a form of its own that a line opens in a modal, with the
 * press that sends it, which lands back on Your pay. No address names a person: each read is of the person
 * signed in. Every route passes the sign-in door, and the API says who may.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\Teaching\Pay\AskAboutEarning;
use App\Http\Controllers\Portal\Teaching\Pay\ShowAskAboutEarning;
use App\Http\Controllers\Portal\Teaching\Pay\ShowPay;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::prefix('portal/teaching/pay')->middleware(RequireSignIn::ALIAS)->name('portal.teaching.pay')->group(function () use ($id): void {
    Route::get('/', ShowPay::class);
    Route::get('/earnings/{instructorEarningId}/question', ShowAskAboutEarning::class)->where('instructorEarningId', $id)->name('.ask');
    Route::put('/earnings/{instructorEarningId}/question', AskAboutEarning::class)->where('instructorEarningId', $id)->name('.question');
});
