<?php

/*
 * Preferences, every choice a signed-in person makes for themselves about this site
 * (`docs/reference/architecture.md`): the page the account menu's entry opens in the modal
 * (App\Http\Controllers\Preferences\ShowPreferences), and the form of its development bar
 * (App\Http\Controllers\DevBar\ChooseDevBar); the theme's form is routes/web/theme.php. Both are a
 * signed-in person's. The page is drawn in the portal's layout, so its route is named as the portal's are,
 * and its shell's reads are asked as theirs (App\Http\Middleware\AskShellReads).
 */

declare(strict_types=1);

use App\Http\Controllers\DevBar\ChooseDevBar;
use App\Http\Controllers\Preferences\ShowPreferences;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::middleware(RequireSignIn::ALIAS)->group(function (): void {
    Route::get('/preferences', ShowPreferences::class)->name('portal.preferences');
    Route::post('/dev-bar', ChooseDevBar::class)->name('devBar.choose');
});
