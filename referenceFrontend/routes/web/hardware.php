<?php

/*
 * The pages of a browser that is hardware (docs/design.md HW-13, HW-4, HW-10): the set-up page, where an
 * admin types a set-up code on the browser, open to anyone since the code is the credential, and the
 * hardware's own page, which draws the screen of the hardware's type. Neither asks for a sign-in, and
 * every call they make for the hardware carries its key and never a person's token
 * (App\Support\Hardware\HardwareApi).
 */

declare(strict_types=1);

use App\Http\Controllers\Hardware\SetUpHardware;
use App\Http\Controllers\Hardware\ShowHardware;
use App\Http\Controllers\Hardware\ShowSetUp;
use Illuminate\Support\Facades\Route;

Route::get('/hardware', ShowHardware::class)->name('hardware.show');
Route::get('/hardware/setUp', ShowSetUp::class)->name('hardware.setUp');
Route::post('/hardware/setUp', SetUpHardware::class)->name('hardware.setUp.send');
