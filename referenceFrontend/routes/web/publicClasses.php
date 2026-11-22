<?php

/*
 * The visitor's Classes page (App\Http\Controllers\Public\Classes\ShowClasses), open to anyone, in the
 * public layout: the courses with a class coming that is for everyone, each with its coming classes. A
 * person signed in is sent on to their own Classes page (routes/web/portalClasses.php).
 */

declare(strict_types=1);

use App\Http\Controllers\Public\Classes\ShowClasses;
use Illuminate\Support\Facades\Route;

Route::get('/classes', ShowClasses::class)->name('public.classes');
