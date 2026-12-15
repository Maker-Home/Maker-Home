<?php

/*
 * The server's sign-in pages (docs/design.md API-13, R37, SEC-16, SEC-18, SEC-20, SEC-32, SEC-59,
 * MEM-21): plain server pages under /signIn, not operations of the API.
 *
 * Every page passes through the pages' one layer ({@see SignInPagesGroup}): their own headers, a
 * refusal or a failure answered as a page of their own, a limit by source before any browser session is
 * opened, the browser's session (the same one the authorization address reads, so a browser signed in
 * here is signed in there), the form errors, Laravel's forgery check, and who acts. Every form that is
 * sent something is held to the sign-in rate limit class by source, and one that emails a link also by
 * the address it goes to: the address typed, or the signed-in person's own sign-in address. Opening a
 * link is held to that class too, since its address carries a secret, which travels in the query string
 * and never in the path (R191): no path parameter of a page is anything but a record's id. An address
 * under `/signIn` no page answers, or a page asked with another method, is answered not found by the
 * pages' own page.
 */

declare(strict_types=1);

use App\Http\Controllers\SignIn\ConfirmAddressPage;
use App\Http\Controllers\SignIn\ConfirmMessageAddressPage;
use App\Http\Controllers\SignIn\EmailedLinkPage;
use App\Http\Controllers\SignIn\LinkPage;
use App\Http\Controllers\SignIn\NewPasswordPage;
use App\Http\Controllers\SignIn\NowherePage;
use App\Http\Controllers\SignIn\ReauthenticationPage;
use App\Http\Controllers\SignIn\ResetPage;
use App\Http\Controllers\SignIn\SecurityPage;
use App\Http\Controllers\SignIn\SecurityReauthenticationPage;
use App\Http\Controllers\SignIn\SignInPage;
use App\Http\Controllers\SignIn\SignOutPage;
use App\Http\Controllers\SignIn\UndoAddressPage;
use App\Http\Middleware\SignInPages\LimitSignInPage;
use App\Http\Middleware\SignInPages\SignInPagesGroup;
use Illuminate\Support\Facades\Route;

Route::middleware(SignInPagesGroup::MIDDLEWARE)
    ->prefix('signIn')
    ->group(function (): void {
        $limited = LimitSignInPage::class;
        $limitedByAddress = LimitSignInPage::class.':address';
        $limitedByOwnAddress = LimitSignInPage::class.':'.LimitSignInPage::OWN_ADDRESS;

        Route::get('/', [SignInPage::class, 'show']);
        Route::post('/password', [SignInPage::class, 'password'])->middleware($limited);
        Route::post('/passkey', [SignInPage::class, 'passkey'])->middleware($limited);
        Route::get('/link', [SignInPage::class, 'linkForm']);
        Route::post('/link', [SignInPage::class, 'link'])->middleware($limitedByAddress);
        Route::get('/linkSent', [SignInPage::class, 'linkSent']);

        Route::get('/reset', [ResetPage::class, 'show']);
        Route::post('/reset', [ResetPage::class, 'send'])->middleware($limitedByAddress);

        Route::get('/links', [LinkPage::class, 'open'])->middleware($limited);
        Route::get('/linkNotWorking', [LinkPage::class, 'notWorking']);

        Route::get('/emailedLink', [EmailedLinkPage::class, 'show']);
        Route::post('/emailedLink', [EmailedLinkPage::class, 'press'])->middleware($limited);

        Route::get('/newPassword', [NewPasswordPage::class, 'show']);
        Route::post('/newPassword', [NewPasswordPage::class, 'set'])->middleware($limited);

        Route::get('/confirmAddress', [ConfirmAddressPage::class, 'show']);
        Route::post('/confirmAddress', [ConfirmAddressPage::class, 'press'])->middleware($limited);
        Route::get('/addressConfirmed', [ConfirmAddressPage::class, 'confirmed']);

        Route::get('/confirmMessageAddress', [ConfirmMessageAddressPage::class, 'show']);
        Route::post('/confirmMessageAddress', [ConfirmMessageAddressPage::class, 'press'])->middleware($limited);
        Route::get('/messageAddressConfirmed', [ConfirmMessageAddressPage::class, 'confirmed']);

        Route::get('/reauthentication/{reauthenticationId}', [ReauthenticationPage::class, 'show']);
        Route::post('/reauthentication/{reauthenticationId}/password', [ReauthenticationPage::class, 'password'])->middleware($limited);
        Route::post('/reauthentication/{reauthenticationId}/link', [ReauthenticationPage::class, 'link'])->middleware($limitedByOwnAddress);
        Route::get('/reauthenticationLink', [ReauthenticationPage::class, 'linkShow']);
        Route::post('/reauthenticationLink', [ReauthenticationPage::class, 'linkPress'])->middleware($limited);

        Route::get('/security', [SecurityPage::class, 'show']);
        Route::post('/security/password', [SecurityPage::class, 'password'])->middleware($limited);
        Route::post('/security/signInAddress', [SecurityPage::class, 'signInAddress'])->middleware($limitedByAddress);
        Route::post('/security/link', [SecurityPage::class, 'link'])->middleware($limitedByOwnAddress);
        Route::get('/securityLink', [SecurityReauthenticationPage::class, 'show']);
        Route::post('/securityLink', [SecurityReauthenticationPage::class, 'press'])->middleware($limited);

        Route::get('/undoAddress', [UndoAddressPage::class, 'show']);
        Route::post('/undoAddress', [UndoAddressPage::class, 'press'])->middleware($limited);
        Route::get('/addressUndone', [UndoAddressPage::class, 'undone']);

        Route::get('/signOut', [SignOutPage::class, 'show']);
        Route::post('/signOut', [SignOutPage::class, 'signOut'])->middleware($limited);

        Route::any('/{rest?}', NowherePage::class)->where('rest', '.*')->fallback();
    });
