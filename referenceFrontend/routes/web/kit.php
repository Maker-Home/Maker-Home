<?php

/*
 * The component page, in each face's layout (/components, /components/portal, /components/admin),
 * served in the local and testing environments only: in production the route does not exist
 * (App\Http\Controllers\Kit\ShowComponents).
 */

declare(strict_types=1);

use App\Enums\EnvironmentName;
use App\Http\Controllers\Kit\ShowComponents;
use Illuminate\Support\Facades\Route;

$environment = config('app.env');
if (EnvironmentName::fromVariable(is_string($environment) ? $environment : null)->servesDevelopmentPages()) {
    Route::get('/components/{face?}', ShowComponents::class)->whereIn('face', ShowComponents::FACES)->name('kit.components');
}
