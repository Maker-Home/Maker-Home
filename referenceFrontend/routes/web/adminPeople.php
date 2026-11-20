<?php

/*
 * The admin screens' people (docs/design.md ADM-1, ADM-2, MEM-10, MEM-14, AGE-8): the list, a new
 * person, a person's page and its forms, and merging two records. From the page also: the link that
 * confirms the email address sent again (SEC-14), a sign-in address given after a photo ID is checked
 * (MEM-21), a chat account tied and untied by hand (SLK-2), an access card assigned, replaced and unassigned, and a phone's badge revoked
 * (ACC-6, ACC-18), the events the person registered for (EVT-7), the person's activity in time order (ADM-2),
 * and the person brought up to date from the import source (MIG-29).
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\People\AddGuardian;
use App\Http\Controllers\Admin\People\AssignAccessCard;
use App\Http\Controllers\Admin\People\ChangePerson;
use App\Http\Controllers\Admin\People\ChangeSignInAddress;
use App\Http\Controllers\Admin\People\CreatePerson;
use App\Http\Controllers\Admin\People\FindGuardian;
use App\Http\Controllers\Admin\People\FindMerge;
use App\Http\Controllers\Admin\People\ListPeople;
use App\Http\Controllers\Admin\People\MergePeople;
use App\Http\Controllers\Admin\People\RefreshFromImport;
use App\Http\Controllers\Admin\People\ReinstatePerson;
use App\Http\Controllers\Admin\People\RemoveGuardian;
use App\Http\Controllers\Admin\People\RevokeBadgeEnrollment;
use App\Http\Controllers\Admin\People\SendEmailConfirmationLink;
use App\Http\Controllers\Admin\People\ShowAssignAccessCard;
use App\Http\Controllers\Admin\People\ShowChangeSignInAddress;
use App\Http\Controllers\Admin\People\ShowCreatePerson;
use App\Http\Controllers\Admin\People\ShowEditDetails;
use App\Http\Controllers\Admin\People\ShowLinkChatAccount;
use App\Http\Controllers\Admin\People\ShowMerge;
use App\Http\Controllers\Admin\People\ShowPerson;
use App\Http\Controllers\Admin\People\ShowPersonAccess;
use App\Http\Controllers\Admin\People\ShowPersonActivity;
use App\Http\Controllers\Admin\People\ShowPersonMessages;
use App\Http\Controllers\Admin\People\ShowPersonRegistrations;
use App\Http\Controllers\Admin\People\SuspendPerson;
use App\Http\Controllers\Admin\People\TieChatAccount;
use App\Http\Controllers\Admin\People\UnassignAccessCard;
use App\Http\Controllers\Admin\People\UntieChatAccount;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/people')->middleware(RequireSignIn::ALIAS)->name('admin.people.')->group(function (): void {
    Route::get('/', ListPeople::class)->name('index');
    Route::get('/new', ShowCreatePerson::class)->name('create');
    Route::post('/', CreatePerson::class)->name('store');
    Route::get('/{personId}', ShowPerson::class)->name('show');
    Route::get('/{personId}/access', ShowPersonAccess::class)->name('access');
    Route::get('/{personId}/accessCards/new', ShowAssignAccessCard::class)->name('accessCards.new');
    Route::post('/{personId}/accessCards', AssignAccessCard::class)->name('accessCards.assign');
    Route::get('/{personId}/accessCards/{accessCardId}/replacement', ShowAssignAccessCard::class)->name('accessCards.replacement');
    Route::post('/{personId}/accessCards/{accessCardId}/replacement', AssignAccessCard::class)->name('accessCards.replace');
    Route::post('/{personId}/accessCards/{accessCardId}/removal', UnassignAccessCard::class)->name('accessCards.unassign');
    Route::post('/{personId}/badgeEnrollments/{badgeEnrollmentId}/revocation', RevokeBadgeEnrollment::class)->name('badgeEnrollments.revoke');
    Route::get('/{personId}/registrations', ShowPersonRegistrations::class)->name('registrations');
    Route::get('/{personId}/messages', ShowPersonMessages::class)->name('messages');
    Route::get('/{personId}/activity', ShowPersonActivity::class)->name('activity');
    Route::get('/{personId}/details/edit', ShowEditDetails::class)->name('details.edit');
    Route::post('/{personId}/details', ChangePerson::class)->name('details');
    Route::post('/{personId}/emailConfirmationLinks', SendEmailConfirmationLink::class)->name('emailLink');
    Route::post('/{personId}/suspension', SuspendPerson::class)->name('suspend');
    Route::post('/{personId}/reinstatement', ReinstatePerson::class)->name('reinstate');
    Route::get('/{personId}/guardians/new', FindGuardian::class)->name('guardians.find');
    Route::post('/{personId}/guardians', AddGuardian::class)->name('guardians.add');
    Route::post('/{personId}/guardians/{guardianPersonId}/removal', RemoveGuardian::class)->name('guardians.remove');
    Route::get('/{personId}/signInAddress/edit', ShowChangeSignInAddress::class)->name('signInAddress.edit');
    Route::post('/{personId}/signInAddress', ChangeSignInAddress::class)->name('signInAddress');
    Route::get('/{personId}/chatAccounts/new', ShowLinkChatAccount::class)->name('chatAccounts.create');
    Route::post('/{personId}/chatAccounts', TieChatAccount::class)->name('chatAccounts.tie');
    Route::post('/{personId}/chatAccounts/{pluginId}/removal', UntieChatAccount::class)->name('chatAccounts.untie');
    Route::post('/{personId}/importRefresh', RefreshFromImport::class)->name('importRefresh');
    Route::get('/{personId}/merges', FindMerge::class)->name('merges.find');
    Route::get('/{personId}/merges/{mergedPersonId}', ShowMerge::class)->name('merge');
    Route::post('/{personId}/merges', MergePeople::class)->name('merges');
});
