<?php

/*
 * The pages of an emailed link (docs/design.md SEC-16, SEC-20, SEC-32, D199): where a sign-in link or a
 * reset link lands, the press of a sign-in link, the new password a reset link sets, the request for a
 * reset link and for a sign-in link, and the two pages every request and every link that does not work
 * are answered with. None is behind the signed-in door: the browser that opens a link, or asks for one,
 * is often signed in as nobody. The paths are App\Support\SignIn\LinkPaths, by which other parts of the
 * frontend reach these pages.
 */

declare(strict_types=1);

use App\ApiClient\FrontendLinkType;
use App\Http\Controllers\SignIn\Links\AskForLink;
use App\Http\Controllers\SignIn\Links\OpenLink;
use App\Http\Controllers\SignIn\Links\PressLink;
use App\Http\Controllers\SignIn\Links\SetNewPassword;
use App\Http\Controllers\SignIn\Links\ShowEmailedLink;
use App\Http\Controllers\SignIn\Links\ShowLinkNotWorking;
use App\Http\Controllers\SignIn\Links\ShowLinkSent;
use App\Http\Controllers\SignIn\Links\ShowNewPassword;
use App\Http\Controllers\SignIn\Links\ShowReset;
use App\Support\SignIn\LinkPaths;
use Illuminate\Support\Facades\Route;

Route::get(LinkPaths::LANDING, OpenLink::class)->name('signIn.link');
Route::get(LinkPaths::EMAILED_LINK, ShowEmailedLink::class)->name('signIn.emailedLink');
Route::post(LinkPaths::EMAILED_LINK, PressLink::class)->name('signIn.emailedLink.press');
Route::get(LinkPaths::NEW_PASSWORD, ShowNewPassword::class)->name('signIn.newPassword');
Route::post(LinkPaths::NEW_PASSWORD, SetNewPassword::class)->name('signIn.newPassword.set');
Route::get(LinkPaths::RESET, ShowReset::class)->name('signIn.reset');
Route::post(LinkPaths::RESET, AskForLink::class)
    ->defaults('type', FrontendLinkType::PasswordReset->value)->defaults('backTo', LinkPaths::RESET)
    ->name('signIn.reset.send');
Route::post(LinkPaths::LINK_REQUEST, AskForLink::class)
    ->defaults('type', FrontendLinkType::SignIn->value)->defaults('backTo', LinkPaths::SIGN_IN)
    ->name('signIn.linkRequest');
Route::get(LinkPaths::LINK_SENT, ShowLinkSent::class)->name('signIn.linkSent');
Route::get(LinkPaths::LINK_NOT_WORKING, ShowLinkNotWorking::class)->name('signIn.linkNotWorking');
