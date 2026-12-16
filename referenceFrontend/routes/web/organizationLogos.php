<?php

/*
 * The organization's logo as anyone may see it (docs/design.md OPS-9): one picture, read from the API
 * with no person's token and passed on, to be kept for a year. Beside it, the installed portal's icon made
 * from the logo at each size the browsers ask for (POR-2), kept as long. The routes stand outside the steps
 * of the web group, which every file here is loaded under (bootstrap/app.php), so they start and read no
 * session and no sign-in, set no cookie, and answer a signed-in member exactly as a visitor. Every page's
 * header draws the logo from here, and every page's head and the manifest name the icons. A size the icon
 * is not made in is answered not found by its controller, so it too opens no session.
 */

declare(strict_types=1);

use App\Http\Controllers\Public\Organization\ShowOrganizationLogo;
use App\Http\Controllers\Public\Organization\ShowOrganizationLogoIcon;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

Route::get('/organization/logos/{organizationLogoId}', ShowOrganizationLogo::class)->where('organizationLogoId', Ids::PATTERN)
    ->withoutMiddleware('web')->name('organization.logo');
Route::get('/organization/logos/{organizationLogoId}/icon/{size}.png', ShowOrganizationLogoIcon::class)->where(['organizationLogoId' => Ids::PATTERN, 'size' => '[A-Za-z0-9-]{1,20}'])
    ->withoutMiddleware('web')->name('organization.logo.icon');
