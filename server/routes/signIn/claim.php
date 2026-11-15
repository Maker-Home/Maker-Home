<?php

/*
 * The claim's pages of the sign-in pages (docs/design.md MIG-4, W-72, SEC-16, SEC-20): the page a
 * claim's link opens, where a first password is chosen and nothing of the record is shown; the page that
 * asks for an address of the person's own where the link's cannot be theirs, and the page that follows
 * it; and the page a claim ends on. The link itself arrives at the pages' one address for links, which
 * sends the browser here. They pass through the pages' one layer ({@see SignInPagesGroup}), and every
 * form is held to the sign-in rate limit class by source, the one that emails a link also by the address
 * typed. This file is read before `pages.php`, whose catch-all comes last.
 */

declare(strict_types=1);

use App\Http\Controllers\SignIn\ClaimPage;
use App\Http\Middleware\SignInPages\LimitSignInPage;
use App\Http\Middleware\SignInPages\SignInPagesGroup;
use Illuminate\Support\Facades\Route;

Route::middleware(SignInPagesGroup::MIDDLEWARE)
    ->prefix('signIn')
    ->group(function (): void {
        Route::get('/claim', [ClaimPage::class, 'show']);
        Route::post('/claim', [ClaimPage::class, 'claim'])->middleware(LimitSignInPage::class);
        Route::get('/claimAddress', [ClaimPage::class, 'address']);
        Route::post('/claimAddress', [ClaimPage::class, 'sendToAddress'])->middleware(LimitSignInPage::class.':address');
        Route::get('/claimLinkSent', [ClaimPage::class, 'linkSent']);
        Route::get('/claimed', [ClaimPage::class, 'claimed']);
    });
