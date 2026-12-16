<?php

/*
 * The admin screens for roles (docs/design.md PRM-3 to PRM-8): the roles, the catalogue of permissions
 * and who holds each, the report of who holds which role, and one person's roles. Each page asks the API
 * and shows what it answers; App\Providers\AdminRolesServiceProvider adds the menu entry. The report
 * also saves who has a shell on the server, a setting (R132). The age bands are shown, read only, beside
 * the permissions (PRM-9). A role's page is its form: its Save answers with the review, which shows the change
 * against the role as stored and who it reaches, and the review's Save, sent to the same address, saves it
 * (PRM-7). Making a role, giving one and changing a holding are each a form's own page, which the page it is
 * opened from shows in a modal.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Roles\ChangeRole;
use App\Http\Controllers\Admin\Roles\ChangeRoleGrant;
use App\Http\Controllers\Admin\Roles\CreateRole;
use App\Http\Controllers\Admin\Roles\EndRoleGrant;
use App\Http\Controllers\Admin\Roles\FindPerson;
use App\Http\Controllers\Admin\Roles\GrantRole;
use App\Http\Controllers\Admin\Roles\ListPermissionHolders;
use App\Http\Controllers\Admin\Roles\ListPermissions;
use App\Http\Controllers\Admin\Roles\ListRoleGrants;
use App\Http\Controllers\Admin\Roles\ListRoles;
use App\Http\Controllers\Admin\Roles\RetireRole;
use App\Http\Controllers\Admin\Roles\SaveShellAccess;
use App\Http\Controllers\Admin\Roles\ShowAgeBands;
use App\Http\Controllers\Admin\Roles\ShowChangeRoleGrant;
use App\Http\Controllers\Admin\Roles\ShowGiveRole;
use App\Http\Controllers\Admin\Roles\ShowNewRole;
use App\Http\Controllers\Admin\Roles\ShowPersonRoles;
use App\Http\Controllers\Admin\Roles\ShowRole;
use App\Http\Middleware\RequireSignIn;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$id = Ids::PATTERN;

Route::prefix('admin/roles')->middleware(RequireSignIn::ALIAS)->name('admin.roles.')->group(function () use ($id): void {
    Route::get('/', ListRoles::class)->name('index');
    Route::get('/new', ShowNewRole::class)->name('new');
    Route::post('/', CreateRole::class)->name('create');
    Route::get('/permissions', ListPermissions::class)->name('permissions');
    Route::get('/permissions/{permissionKey}', ListPermissionHolders::class)->where('permissionKey', '[a-z][A-Za-z]*(\.[a-z][A-Za-z]*)+')->name('holders');
    Route::get('/age-bands', ShowAgeBands::class)->name('ageBands');
    Route::get('/holdings', ListRoleGrants::class)->name('holdings');
    Route::put('/shell-access', SaveShellAccess::class)->name('shellAccess');
    Route::match(['GET', 'POST'], '/people', FindPerson::class)->name('people');
    Route::get('/people/{personId}', ShowPersonRoles::class)->where('personId', $id)->name('person');
    Route::get('/people/{personId}/give', ShowGiveRole::class)->where('personId', $id)->name('giveForm');
    Route::post('/people/{personId}', GrantRole::class)->where('personId', $id)->name('give');
    Route::get('/people/{personId}/{roleGrantId}/change', ShowChangeRoleGrant::class)->where(['personId' => $id, 'roleGrantId' => $id])->name('changeGivenForm');
    Route::patch('/people/{personId}/{roleGrantId}', ChangeRoleGrant::class)->where(['personId' => $id, 'roleGrantId' => $id])->name('changeGiven');
    Route::delete('/people/{personId}/{roleGrantId}', EndRoleGrant::class)->where(['personId' => $id, 'roleGrantId' => $id])->name('endGiven');
    Route::get('/{roleId}', ShowRole::class)->where('roleId', $id)->name('show');
    Route::patch('/{roleId}', ChangeRole::class)->where('roleId', $id)->name('change');
    Route::delete('/{roleId}', RetireRole::class)->where('roleId', $id)->name('retire');
});
