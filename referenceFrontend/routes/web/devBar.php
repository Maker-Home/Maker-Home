<?php

/*
 * One call the development bar lists, opened to show its request and its response (docs/design.md D275,
 * R665): served in the local and testing environments only, as the component page is; in production the
 * route does not exist (App\Http\Controllers\DevBar\ShowApiCall).
 */

declare(strict_types=1);

use App\Enums\EnvironmentName;
use App\Http\Controllers\DevBar\ShowApiCall;
use Illuminate\Support\Facades\Route;

$environment = config('app.env');
if (EnvironmentName::fromVariable(is_string($environment) ? $environment : null)->servesDevelopmentPages()) {
    Route::get('/development/calls/{callId}', ShowApiCall::class)->where('callId', '[0-9a-f]{32}')->name('devBar.call');
}
