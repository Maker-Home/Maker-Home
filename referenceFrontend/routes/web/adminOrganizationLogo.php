<?php

/*
 * The organization's logo on the Settings page (docs/design.md OPS-9): setting it and removing it, from
 * the card The organization. A file of its own, since /admin/settings/{settingKey} would take `logo` as
 * a setting's key. Under /admin, behind the sign-in door.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Settings\RemoveOrganizationLogo;
use App\Http\Controllers\Admin\Settings\SetOrganizationLogo;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/organization/logo')->middleware(RequireSignIn::ALIAS)->name('admin.organization.logo')->group(function (): void {
    Route::post('/', SetOrganizationLogo::class)->name('.set');
    Route::delete('/', RemoveOrganizationLogo::class)->name('.remove');
});
