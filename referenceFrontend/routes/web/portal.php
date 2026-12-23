<?php

/*
 * The member portal: a signed-in person's own pages, made for a phone first (`docs/requirements/portal.md`).
 * Every route here passes the sign-in door: the home, the profile, which is its form and is saved by a PATCH to its own
 * address, with the form of a separate address for messages and the form of one's own date of birth, and a guardian's
 * page for each child, which is the child's form and is saved alike,
 * and the security page. App\Providers\PortalServiceProvider adds their menu entries. The manifest, the
 * service worker and the badge page, which a browser fetches with nobody signed in, are
 * routes/web/portalShell.php.
 */

declare(strict_types=1);

use App\Http\Controllers\Portal\Home\ShowHome;
use App\Http\Controllers\Portal\Profile\RemoveMessageEmail;
use App\Http\Controllers\Portal\Profile\SetDateOfBirth;
use App\Http\Controllers\Portal\Profile\SetMessageEmail;
use App\Http\Controllers\Portal\Profile\ShowChild;
use App\Http\Controllers\Portal\Profile\ShowDateOfBirthForm;
use App\Http\Controllers\Portal\Profile\ShowMessageEmailForm;
use App\Http\Controllers\Portal\Profile\ShowProfile;
use App\Http\Controllers\Portal\Profile\UpdateChild;
use App\Http\Controllers\Portal\Profile\UpdateProfile;
use App\Http\Controllers\Portal\Security\EndAllSignInSessions;
use App\Http\Controllers\Portal\Security\EndSignInSession;
use App\Http\Controllers\Portal\Security\MakePersonalToken;
use App\Http\Controllers\Portal\Security\RevokePersonalToken;
use App\Http\Controllers\Portal\Security\ShowSecurity;
use App\Http\Middleware\RequireSignIn;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$id = Ids::PATTERN;

Route::prefix('portal')->middleware(RequireSignIn::ALIAS)->name('portal.')->group(function () use ($id): void {
    Route::get('/', ShowHome::class)->name('home');

    Route::get('/profile', ShowProfile::class)->name('profile');
    Route::patch('/profile', UpdateProfile::class)->name('profile.update');
    Route::get('/profile/message-email', ShowMessageEmailForm::class)->name('profile.messageEmail');
    Route::put('/profile/message-email', SetMessageEmail::class)->name('profile.messageEmail.set');
    Route::delete('/profile/message-email', RemoveMessageEmail::class)->name('profile.messageEmail.remove');
    Route::get('/profile/date-of-birth', ShowDateOfBirthForm::class)->name('profile.dateOfBirth');
    Route::put('/profile/date-of-birth', SetDateOfBirth::class)->name('profile.dateOfBirth.set');
    Route::get('/profile/children/{personId}', ShowChild::class)->where('personId', $id)->name('profile.child');
    Route::patch('/profile/children/{personId}', UpdateChild::class)->where('personId', $id)->name('profile.updateChild');

    Route::get('/security', ShowSecurity::class)->name('security');
    Route::delete('/security/sessions', EndAllSignInSessions::class)->name('security.endAll');
    Route::delete('/security/sessions/{signInSessionId}', EndSignInSession::class)->where('signInSessionId', $id)->name('security.end');
    Route::post('/security/personal-tokens', MakePersonalToken::class)->name('security.makeToken');
    Route::delete('/security/personal-tokens/{personalTokenId}', RevokePersonalToken::class)->where('personalTokenId', $id)->name('security.revokeToken');
});
