<?php

/*
 * The component page, in each face's layout (/components, /components/portal, /components/admin), and
 * in the kit's own shell in each area (/components/shell/public, member, admin), with a sample form's
 * page that it opens in the modal (/components/modal), served in the local and testing environments
 * only: in production none of these routes exists (App\Http\Controllers\Kit\ShowComponents,
 * ShowComponentShell, ShowSampleForm, SaveSampleForm).
 */

declare(strict_types=1);

use App\Enums\EnvironmentName;
use App\Enums\PageArea;
use App\Http\Controllers\Kit\SaveSampleForm;
use App\Http\Controllers\Kit\ShowComponents;
use App\Http\Controllers\Kit\ShowComponentShell;
use App\Http\Controllers\Kit\ShowSampleForm;
use Illuminate\Support\Facades\Route;

$environment = config('app.env');
if (EnvironmentName::fromVariable(is_string($environment) ? $environment : null)->servesDevelopmentPages()) {
    Route::get('/components/shell/{area}', ShowComponentShell::class)
        ->whereIn('area', array_map(static fn (PageArea $area): string => $area->value, PageArea::cases()))
        ->name('kit.shell');
    Route::get('/components/modal', ShowSampleForm::class)->name('kit.modal');
    Route::post('/components/modal', SaveSampleForm::class)->name('kit.modal.save');
    Route::get('/components/{face?}', ShowComponents::class)->whereIn('face', ShowComponents::FACES)->name('kit.components');
}
