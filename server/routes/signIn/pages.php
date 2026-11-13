<?php

/*
 * The server's sign-in pages (docs/design.md API-13, R37, SEC-16, SEC-18, SEC-20, SEC-32, SEC-59,
 * MEM-21): plain server pages under /signIn, not operations of the API.
 *
 * Every page carries the pages' own headers and answers a refusal or a failure as a page of its own,
 * runs on the browser's session (the same one the authorization address reads, so a browser signed in
 * here is signed in there), shares the form errors with its view, passes Laravel's forgery check, and
 * acts as the system at that page. Every form that is sent something is held to the sign-in rate limit
 * class by source, and one that emails a link also by the address it goes to. Opening a link is held to
 * that class too, since its address carries a secret.
 */

declare(strict_types=1);

use App\Http\Controllers\SignIn\ConfirmAddressPage;
use App\Http\Controllers\SignIn\EmailedLinkPage;
use App\Http\Controllers\SignIn\FreshProofPage;
use App\Http\Controllers\SignIn\LinkPage;
use App\Http\Controllers\SignIn\NewPasswordPage;
use App\Http\Controllers\SignIn\ResetPage;
use App\Http\Controllers\SignIn\SecurityPage;
use App\Http\Controllers\SignIn\SignInPage;
use App\Http\Controllers\SignIn\SignOutPage;
use App\Http\Middleware\SignInPages\ActOnSignInPage;
use App\Http\Middleware\SignInPages\AnswerAsPage;
use App\Http\Middleware\SignInPages\LimitSignInPage;
use App\Http\Middleware\SignInPages\PageHeaders;
use App\Http\Middleware\SignInPages\PreventForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

Route::middleware([PageHeaders::class, AnswerAsPage::class, StartSession::class, ShareErrorsFromSession::class, PreventForgery::class, ActOnSignInPage::class])
    ->prefix('signIn')
    ->group(function (): void {
        $limited = LimitSignInPage::class;
        $limitedByAddress = LimitSignInPage::class.':address';

        Route::get('/', [SignInPage::class, 'show']);
        Route::post('/password', [SignInPage::class, 'password'])->middleware($limited);
        Route::post('/link', [SignInPage::class, 'link'])->middleware($limitedByAddress);
        Route::get('/linkSent', [SignInPage::class, 'linkSent']);

        Route::get('/reset', [ResetPage::class, 'show']);
        Route::post('/reset', [ResetPage::class, 'send'])->middleware($limitedByAddress);

        Route::get('/links/{secret}', [LinkPage::class, 'open'])->middleware($limited);
        Route::get('/linkNotWorking', [LinkPage::class, 'notWorking']);
        Route::get('/secondFactorUnavailable', [LinkPage::class, 'secondFactorUnavailable']);

        Route::get('/emailedLink', [EmailedLinkPage::class, 'show']);
        Route::post('/emailedLink', [EmailedLinkPage::class, 'press'])->middleware($limited);

        Route::get('/newPassword', [NewPasswordPage::class, 'show']);
        Route::post('/newPassword', [NewPasswordPage::class, 'set'])->middleware($limited);

        Route::get('/confirmAddress', [ConfirmAddressPage::class, 'show']);
        Route::post('/confirmAddress', [ConfirmAddressPage::class, 'press'])->middleware($limited);
        Route::get('/addressConfirmed', [ConfirmAddressPage::class, 'confirmed']);

        Route::get('/freshProof/{proofId}', [FreshProofPage::class, 'show']);
        Route::post('/freshProof/{proofId}/password', [FreshProofPage::class, 'password'])->middleware($limited);
        Route::post('/freshProof/{proofId}/link', [FreshProofPage::class, 'link'])->middleware($limited);
        Route::get('/freshProofLink', [FreshProofPage::class, 'linkShow']);
        Route::post('/freshProofLink', [FreshProofPage::class, 'linkPress'])->middleware($limited);

        Route::get('/security', [SecurityPage::class, 'show']);
        Route::post('/security/password', [SecurityPage::class, 'password'])->middleware($limited);
        Route::post('/security/signInAddress', [SecurityPage::class, 'signInAddress'])->middleware($limited);

        Route::get('/signOut', [SignOutPage::class, 'show']);
        Route::post('/signOut', [SignOutPage::class, 'signOut'])->middleware($limited);
    });
