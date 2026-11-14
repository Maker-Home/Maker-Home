<?php

/*
 * The admin screens' people (docs/design.md ADM-1, ADM-2, MEM-10, MEM-14, AGE-8): the list, a new
 * person, a person's page and its forms, and merging two records. From the page also: the link that
 * confirms the email address sent again (SEC-14), a sign-in address given after a photo ID is checked
 * (MEM-21), a chat account tied and untied by hand (SLK-2), and the person brought up to date from the
 * import source (MIG-29).
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\People\AddGuardian;
use App\Http\Controllers\Admin\People\ChangePersonDateOfBirth;
use App\Http\Controllers\Admin\People\ChangePersonName;
use App\Http\Controllers\Admin\People\ChangeSignInAddress;
use App\Http\Controllers\Admin\People\CreatePerson;
use App\Http\Controllers\Admin\People\ListPeople;
use App\Http\Controllers\Admin\People\MergePeople;
use App\Http\Controllers\Admin\People\RefreshFromImport;
use App\Http\Controllers\Admin\People\ReinstatePerson;
use App\Http\Controllers\Admin\People\RemoveGuardian;
use App\Http\Controllers\Admin\People\SendEmailConfirmationLink;
use App\Http\Controllers\Admin\People\ShowCreatePerson;
use App\Http\Controllers\Admin\People\ShowMerge;
use App\Http\Controllers\Admin\People\ShowPerson;
use App\Http\Controllers\Admin\People\SuspendPerson;
use App\Http\Controllers\Admin\People\TieChatAccount;
use App\Http\Controllers\Admin\People\UntieChatAccount;
use App\Http\Controllers\Admin\People\UpdatePersonDetails;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/people')->middleware(RequireSignIn::ALIAS)->name('admin.people.')->group(function (): void {
    Route::get('/', ListPeople::class)->name('index');
    Route::get('/new', ShowCreatePerson::class)->name('create');
    Route::post('/', CreatePerson::class)->name('store');
    Route::get('/{personId}', ShowPerson::class)->name('show');
    Route::post('/{personId}/details', UpdatePersonDetails::class)->name('details');
    Route::post('/{personId}/emailConfirmationLinks', SendEmailConfirmationLink::class)->name('emailLink');
    Route::post('/{personId}/name', ChangePersonName::class)->name('name');
    Route::post('/{personId}/dateOfBirth', ChangePersonDateOfBirth::class)->name('dateOfBirth');
    Route::post('/{personId}/suspension', SuspendPerson::class)->name('suspend');
    Route::post('/{personId}/reinstatement', ReinstatePerson::class)->name('reinstate');
    Route::post('/{personId}/guardians', AddGuardian::class)->name('guardians.add');
    Route::post('/{personId}/guardians/{guardianPersonId}/removal', RemoveGuardian::class)->name('guardians.remove');
    Route::post('/{personId}/signInAddress', ChangeSignInAddress::class)->name('signInAddress');
    Route::post('/{personId}/chatAccounts', TieChatAccount::class)->name('chatAccounts.tie');
    Route::post('/{personId}/chatAccounts/{providerId}/removal', UntieChatAccount::class)->name('chatAccounts.untie');
    Route::post('/{personId}/importRefresh', RefreshFromImport::class)->name('importRefresh');
    Route::get('/{personId}/merges/{mergedPersonId}', ShowMerge::class)->name('merge');
    Route::post('/{personId}/merges', MergePeople::class)->name('merges');
});
