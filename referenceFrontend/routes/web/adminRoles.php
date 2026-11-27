<?php

/*
 * The admin screens for roles (docs/design.md PRM-3 to PRM-8): the roles, the catalogue of permissions
 * and who holds each, the report of who holds which role, and one person's roles. Each page asks the API
 * and shows what it answers; App\Providers\AdminRolesServiceProvider adds the menu entry. The report
 * also saves who has a shell on the server, a setting (R132). The age bands are shown, read only, beside
 * the permissions (PRM-9). A change of a role is first sent to a step that shows it against the role as
 * stored and who it reaches, and is saved from there (PRM-7). Making a role, giving one and changing a
 * holding are each a form's own page, which the page it is opened from shows in a modal.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Roles\ChangeGivenRole;
use App\Http\Controllers\Admin\Roles\ChangeRole;
use App\Http\Controllers\Admin\Roles\CreateRole;
use App\Http\Controllers\Admin\Roles\EndGivenRole;
use App\Http\Controllers\Admin\Roles\FindPerson;
use App\Http\Controllers\Admin\Roles\GiveRole;
use App\Http\Controllers\Admin\Roles\ListGivenRoles;
use App\Http\Controllers\Admin\Roles\ListPermissionHolders;
use App\Http\Controllers\Admin\Roles\ListPermissions;
use App\Http\Controllers\Admin\Roles\ListRoles;
use App\Http\Controllers\Admin\Roles\RetireRole;
use App\Http\Controllers\Admin\Roles\ReviewRoleChange;
use App\Http\Controllers\Admin\Roles\SaveShellAccess;
use App\Http\Controllers\Admin\Roles\ShowAgeBands;
use App\Http\Controllers\Admin\Roles\ShowChangeGivenRole;
use App\Http\Controllers\Admin\Roles\ShowGiveRole;
use App\Http\Controllers\Admin\Roles\ShowNewRole;
use App\Http\Controllers\Admin\Roles\ShowPersonRoles;
use App\Http\Controllers\Admin\Roles\ShowRole;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::prefix('admin/roles')->middleware(RequireSignIn::ALIAS)->name('admin.roles.')->group(function () use ($id): void {
    Route::get('/', ListRoles::class)->name('index');
    Route::get('/new', ShowNewRole::class)->name('new');
    Route::post('/', CreateRole::class)->name('create');
    Route::get('/permissions', ListPermissions::class)->name('permissions');
    Route::get('/permissions/{permissionKey}', ListPermissionHolders::class)->where('permissionKey', '[a-z][A-Za-z]*(\.[a-z][A-Za-z]*)+')->name('holders');
    Route::get('/ageBands', ShowAgeBands::class)->name('ageBands');
    Route::get('/holdings', ListGivenRoles::class)->name('holdings');
    Route::put('/shellAccess', SaveShellAccess::class)->name('shellAccess');
    Route::get('/people', FindPerson::class)->name('people');
    Route::get('/people/{personId}', ShowPersonRoles::class)->where('personId', $id)->name('person');
    Route::get('/people/{personId}/give', ShowGiveRole::class)->where('personId', $id)->name('giveForm');
    Route::post('/people/{personId}', GiveRole::class)->where('personId', $id)->name('give');
    Route::get('/people/{personId}/{givenRoleId}/change', ShowChangeGivenRole::class)->where(['personId' => $id, 'givenRoleId' => $id])->name('changeGivenForm');
    Route::patch('/people/{personId}/{givenRoleId}', ChangeGivenRole::class)->where(['personId' => $id, 'givenRoleId' => $id])->name('changeGiven');
    Route::delete('/people/{personId}/{givenRoleId}', EndGivenRole::class)->where(['personId' => $id, 'givenRoleId' => $id])->name('endGiven');
    Route::get('/{roleId}', ShowRole::class)->where('roleId', $id)->name('show');
    Route::get('/{roleId}/edit', [ShowRole::class, 'edit'])->where('roleId', $id)->name('edit');
    Route::post('/{roleId}/review', ReviewRoleChange::class)->where('roleId', $id)->name('review');
    Route::patch('/{roleId}', ChangeRole::class)->where('roleId', $id)->name('change');
    Route::delete('/{roleId}', RetireRole::class)->where('roleId', $id)->name('retire');
});
