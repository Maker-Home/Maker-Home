<?php

/*
 * The admin screens' people (docs/design.md ADM-1, ADM-2, MEM-10, MEM-14, AGE-8): the list, a new
 * person, with the search of the roll for its guardian, a person's page and its forms, and merging two records. From the page also: the link that
 * confirms the email address sent again (SEC-14), a sign-in address given after a photo ID is checked
 * (MEM-21), a chat account tied and untied by hand (SLK-2), a message an admin writes to the person (ADM-2), an access card assigned, replaced and unassigned, and a phone's badge revoked
 * (ACC-6, ACC-18), the sessions the person registered for (EVT-7), the person's activity in time order (ADM-2),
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
use App\Http\Controllers\Admin\People\FindNewGuardian;
use App\Http\Controllers\Admin\People\ListPeople;
use App\Http\Controllers\Admin\People\MergePeople;
use App\Http\Controllers\Admin\People\RefreshFromImport;
use App\Http\Controllers\Admin\People\ReinstatePerson;
use App\Http\Controllers\Admin\People\RemoveGuardian;
use App\Http\Controllers\Admin\People\RevokeBadgeEnrollment;
use App\Http\Controllers\Admin\People\SendAdminMessage;
use App\Http\Controllers\Admin\People\SendEmailConfirmationLink;
use App\Http\Controllers\Admin\People\ShowAssignAccessCard;
use App\Http\Controllers\Admin\People\ShowChangeSignInAddress;
use App\Http\Controllers\Admin\People\ShowCreatePerson;
use App\Http\Controllers\Admin\People\ShowLinkChatAccount;
use App\Http\Controllers\Admin\People\ShowMerge;
use App\Http\Controllers\Admin\People\ShowPerson;
use App\Http\Controllers\Admin\People\ShowSendAdminMessage;
use App\Http\Controllers\Admin\People\SuspendPerson;
use App\Http\Controllers\Admin\People\TieChatAccount;
use App\Http\Controllers\Admin\People\UnassignAccessCard;
use App\Http\Controllers\Admin\People\UntieChatAccount;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/people')->middleware(RequireSignIn::ALIAS)->name('admin.people.')->group(function (): void {
    Route::get('/', ListPeople::class)->name('index');
    Route::get('/new', ShowCreatePerson::class)->name('create');
    Route::match(['GET', 'POST'], '/new/guardian', FindNewGuardian::class)->name('create.guardian');
    Route::post('/', CreatePerson::class)->name('store');
    Route::get('/{personId}', ShowPerson::class)->name('show');
    Route::patch('/{personId}', ChangePerson::class)->name('change');
    Route::get('/{personId}/access-cards/new', ShowAssignAccessCard::class)->name('accessCards.new');
    Route::post('/{personId}/access-cards', AssignAccessCard::class)->name('accessCards.assign');
    Route::get('/{personId}/access-cards/{accessCardId}/replacement', ShowAssignAccessCard::class)->name('accessCards.replacement');
    Route::post('/{personId}/access-cards/{accessCardId}/replacement', AssignAccessCard::class)->name('accessCards.replace');
    Route::post('/{personId}/access-cards/{accessCardId}/removal', UnassignAccessCard::class)->name('accessCards.unassign');
    Route::post('/{personId}/badge-enrollments/{badgeEnrollmentId}/revocation', RevokeBadgeEnrollment::class)->name('badgeEnrollments.revoke');
    Route::post('/{personId}/email-confirmation-links', SendEmailConfirmationLink::class)->name('emailLink');
    Route::post('/{personId}/suspension', SuspendPerson::class)->name('suspend');
    Route::post('/{personId}/reinstatement', ReinstatePerson::class)->name('reinstate');
    Route::match(['GET', 'POST'], '/{personId}/guardians/new', FindGuardian::class)->name('guardians.find');
    Route::post('/{personId}/guardians', AddGuardian::class)->name('guardians.add');
    Route::post('/{personId}/guardians/{guardianPersonId}/removal', RemoveGuardian::class)->name('guardians.remove');
    Route::get('/{personId}/sign-in-address/new', ShowChangeSignInAddress::class)->name('signInAddress.new');
    Route::post('/{personId}/sign-in-address', ChangeSignInAddress::class)->name('signInAddress');
    Route::get('/{personId}/chat-accounts/new', ShowLinkChatAccount::class)->name('chatAccounts.create');
    Route::post('/{personId}/chat-accounts', TieChatAccount::class)->name('chatAccounts.tie');
    Route::post('/{personId}/chat-accounts/{pluginId}/removal', UntieChatAccount::class)->name('chatAccounts.untie');
    Route::get('/{personId}/admin-messages/new', ShowSendAdminMessage::class)->name('adminMessages.create');
    Route::post('/{personId}/admin-messages', SendAdminMessage::class)->name('adminMessages.send');
    Route::post('/{personId}/import-refresh', RefreshFromImport::class)->name('importRefresh');
    Route::match(['GET', 'POST'], '/{personId}/merges/find', FindMerge::class)->name('merges.find');
    Route::get('/{personId}/merges/{mergedPersonId}', ShowMerge::class)->name('merge');
    Route::post('/{personId}/merges', MergePeople::class)->name('merges');
});
