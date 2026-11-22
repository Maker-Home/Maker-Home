<?php

/*
 * The organization's logo as anyone may see it (docs/design.md OPS-9): one picture, read from the API
 * with no person's token and passed on, to be kept for a year. The route stands outside the steps of the
 * web group, which every file here is loaded under (bootstrap/app.php), so it starts and reads no session
 * and no sign-in, sets no cookie, and answers a signed-in member exactly as a visitor. Every page's header
 * draws the logo from here.
 */

declare(strict_types=1);

use App\Http\Controllers\Public\Organization\ShowOrganizationLogo;
use Illuminate\Support\Facades\Route;

Route::get('/organization/logos/{organizationLogoId}', ShowOrganizationLogo::class)->where('organizationLogoId', '[A-Za-z0-9]{22}')
    ->withoutMiddleware('web')->name('organization.logo');
