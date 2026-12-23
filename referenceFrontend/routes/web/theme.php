<?php

/*
 * The site's theme a signed-in person chooses (`docs/reference/architecture.md`, API-27): the form the control
 * of Preferences sends (App\Http\Controllers\Theme\ChooseTheme). A page for nobody signed in is light
 * and offers no control, so the route is for a signed-in person.
 */

declare(strict_types=1);

use App\Http\Controllers\Theme\ChooseTheme;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::post('/theme', ChooseTheme::class)->middleware(RequireSignIn::ALIAS)->name('theme.choose');
