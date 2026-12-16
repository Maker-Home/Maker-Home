<?php

/*
 * The dialog that confirms it is you (docs/design.md SEC-59, SEC-21, D200). A kept form's answer goes
 * to the form's own address, where App\Http\Middleware\ConfirmAndResume gives it; a page's answer goes
 * to /confirm, which opens the page again. /confirm/cancel is the dialog's Cancel link, and /confirm
 * itself, read, is where a person comes back once they had to sign in again on the way, which carries on
 * with what waited. The pages of a
 * reauthentication's emailed link, under /confirm/link, are a route file of their own.
 */

declare(strict_types=1);

use App\Http\Controllers\Reauthentication\CancelConfirm;
use App\Http\Controllers\Reauthentication\ConfirmPage;
use App\Http\Controllers\Reauthentication\ResumeAfterSignIn;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::post('/confirm', ConfirmPage::class)->middleware(RequireSignIn::ALIAS)->name('confirm.give');
Route::get('/confirm/cancel', CancelConfirm::class)->middleware(RequireSignIn::ALIAS)->name('confirm.cancel');
Route::get('/confirm', ResumeAfterSignIn::class)->middleware(RequireSignIn::ALIAS)->name('confirm.resume');
