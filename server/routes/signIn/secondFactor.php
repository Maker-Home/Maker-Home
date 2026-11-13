<?php

/*
 * The second factor's pages (docs/design.md API-13, SEC-2, SEC-59, D117): the step after the first
 * factor, for a sign-in, a fresh proof and a change on the security page, and the page on the security
 * pages where a person sets up and removes their second factors. Plain server pages under /signIn, in
 * the sign-in pages' own group (routes/signIn/pages.php says what it gives), with the pages' own
 * headers; every form is held to the sign-in rate limit class by source, and an answer to the step is
 * also counted against the person it is meant for by the second factor part's checks.
 */

declare(strict_types=1);

use App\Http\Controllers\SignIn\SecondFactor\AuthenticatorPage;
use App\Http\Controllers\SignIn\SecondFactor\ChangeStepPage;
use App\Http\Controllers\SignIn\SecondFactor\FactorsPage;
use App\Http\Controllers\SignIn\SecondFactor\PasskeyPage;
use App\Http\Controllers\SignIn\SecondFactor\ProofStepPage;
use App\Http\Controllers\SignIn\SecondFactor\SignInStepPage;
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

        foreach ([
            'secondFactor' => SignInStepPage::class,
            'secondFactor/proof/{proofId}' => ProofStepPage::class,
            'secondFactor/change' => ChangeStepPage::class,
        ] as $path => $page) {
            Route::get('/'.$path, [$page, 'show']);
            Route::post('/'.$path.'/code', [$page, 'code'])->middleware($limited);
            Route::post('/'.$path.'/recoveryCode', [$page, 'recoveryCode'])->middleware($limited);
            Route::post('/'.$path.'/passkey', [$page, 'passkey'])->middleware($limited);
        }

        Route::get('/security/secondFactor', [FactorsPage::class, 'show']);
        Route::post('/security/secondFactor/authenticator', [FactorsPage::class, 'beginAuthenticator'])->middleware($limited);
        Route::get('/security/secondFactor/authenticator', [AuthenticatorPage::class, 'show']);
        Route::post('/security/secondFactor/authenticator/confirm', [AuthenticatorPage::class, 'confirm'])->middleware($limited);
        Route::post('/security/secondFactor/passkey', [FactorsPage::class, 'beginPasskey'])->middleware($limited);
        Route::get('/security/secondFactor/passkey', [PasskeyPage::class, 'show']);
        Route::post('/security/secondFactor/passkey/register', [PasskeyPage::class, 'register'])->middleware($limited);
        Route::post('/security/secondFactor/recoveryCodes', [FactorsPage::class, 'newRecoveryCodes'])->middleware($limited);
        Route::get('/security/secondFactor/recoveryCodes', [FactorsPage::class, 'recoveryCodes']);
        Route::post('/security/secondFactor/authenticators/{authenticatorId}/remove', [FactorsPage::class, 'removeAuthenticator'])->middleware($limited);
        Route::post('/security/secondFactor/passkeys/{passkeyId}/remove', [FactorsPage::class, 'removePasskey'])->middleware($limited);
    });
