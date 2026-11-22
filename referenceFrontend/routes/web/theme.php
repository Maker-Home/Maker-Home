<?php

/*
 * The site's theme a person chooses (docs/design.md section 5.4, API-27): the form the header's control
 * sends, for anyone, signed in or not (App\Http\Controllers\Theme\ChooseTheme).
 */

declare(strict_types=1);

use App\Http\Controllers\Theme\ChooseTheme;
use Illuminate\Support\Facades\Route;

Route::post('/theme', ChooseTheme::class)->name('theme.choose');
