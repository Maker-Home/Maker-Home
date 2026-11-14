<?php

/*
 * The component page, in each face's layout (/components, /components/portal, /components/admin), and
 * in the kit's own shell in each area (/components/shell/public, member, admin), served in the local
 * and testing environments only: in production neither route exists
 * (App\Http\Controllers\Kit\ShowComponents, ShowComponentShell).
 */

declare(strict_types=1);

use App\Enums\EnvironmentName;
use App\Enums\PageArea;
use App\Http\Controllers\Kit\ShowComponents;
use App\Http\Controllers\Kit\ShowComponentShell;
use Illuminate\Support\Facades\Route;

$environment = config('app.env');
if (EnvironmentName::fromVariable(is_string($environment) ? $environment : null)->servesDevelopmentPages()) {
    Route::get('/components/shell/{area}', ShowComponentShell::class)
        ->whereIn('area', array_map(static fn (PageArea $area): string => $area->value, PageArea::cases()))
        ->name('kit.shell');
    Route::get('/components/{face?}', ShowComponents::class)->whereIn('face', ShowComponents::FACES)->name('kit.components');
}
