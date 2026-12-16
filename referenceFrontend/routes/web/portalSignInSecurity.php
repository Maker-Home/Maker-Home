<?php

/*
 * The portal's pages for how a person signs in (docs/design.md POR-16, SEC-59, API-13, D199, D200): How
 * you sign in, the one page of their sign-in address, password, second factors and recovery codes, whose
 * presses on second factors are in routes/web/portalSecondFactors.php and routes/web/portalPasskeys.php;
 * the form that changes the password and the one that asks to change the sign-in address. Each form asks its reauthentication on its own page and gives it in
 * the same post as the change, so nothing is kept between the two; a person with no second factor may be
 * sent a link for the reauthentication instead. Every route passes the sign-in door.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\SignInSecurity\ChangePassword;
use App\Http\Controllers\Portal\SignInSecurity\ChangeSignInAddress;
use App\Http\Controllers\Portal\SignInSecurity\SendReauthenticationLink;
use App\Http\Controllers\Portal\SignInSecurity\ShowPasswordForm;
use App\Http\Controllers\Portal\SignInSecurity\ShowSignInAddressForm;
use App\Http\Controllers\Portal\SignInSecurity\ShowSignInSecurity;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('portal/security')->middleware(RequireSignIn::ALIAS)->name('portal.security.')->group(function (): void {
    Route::get('/sign-in', ShowSignInSecurity::class)->name('signIn');

    Route::get('/password', ShowPasswordForm::class)->name('password');
    Route::post('/password', ChangePassword::class)->name('password.change');
    Route::post('/password/link', SendReauthenticationLink::class)->defaults(SendReauthenticationLink::PAGE, ChangePassword::FORM)->name('password.link');

    Route::get('/sign-in-address', ShowSignInAddressForm::class)->name('signInAddress');
    Route::post('/sign-in-address', ChangeSignInAddress::class)->name('signInAddress.change');
    Route::post('/sign-in-address/link', SendReauthenticationLink::class)->defaults(SendReauthenticationLink::PAGE, ChangeSignInAddress::FORM)->name('signInAddress.link');
});
