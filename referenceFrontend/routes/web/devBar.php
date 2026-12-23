<?php

/*
 * One call the development bar lists, opened to show its request and its response
 * (`docs/reference/architecture.md`): served on any site, to the session that made the call (App\Http\Controllers\DevBar\ShowApiCall).
 */

declare(strict_types=1);

use App\Http\Controllers\DevBar\ShowApiCall;
use Illuminate\Support\Facades\Route;

Route::get('/development/calls/{callId}', ShowApiCall::class)->where('callId', '[0-9a-f]{32}')->name('devBar.call');
