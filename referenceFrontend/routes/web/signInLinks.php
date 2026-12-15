<?php

/*
 * The pages of an emailed link (docs/design.md API-13, SEC-14, SEC-16, SEC-20, SEC-32, MEM-21, D199):
 * where every link of the server's sign-in pages lands, whatever its type; the press of a sign-in link;
 * the password a set-up or reset link sets; the press of a link that confirms a new sign-in address,
 * undoes a change of it or confirms an address for messages, with the page that says each is done; the
 * request for a reset link and for a sign-in link; and the two pages every request and every link that
 * does not work are answered with. None is behind the signed-in door: the browser that opens a link, or
 * asks for one, is often signed in as nobody. The paths are App\Support\SignIn\LinkPaths, by which other
 * parts of the frontend reach these pages.
 */

declare(strict_types=1);

use App\ApiClient\RequestSignInLinkRequestType;
use App\Http\Controllers\SignIn\Links\AskForLink;
use App\Http\Controllers\SignIn\Links\ConfirmAddress;
use App\Http\Controllers\SignIn\Links\ConfirmMessageAddress;
use App\Http\Controllers\SignIn\Links\OpenLink;
use App\Http\Controllers\SignIn\Links\PressLink;
use App\Http\Controllers\SignIn\Links\SetNewPassword;
use App\Http\Controllers\SignIn\Links\ShowConfirmAddress;
use App\Http\Controllers\SignIn\Links\ShowConfirmMessageAddress;
use App\Http\Controllers\SignIn\Links\ShowEmailedLink;
use App\Http\Controllers\SignIn\Links\ShowLinkDone;
use App\Http\Controllers\SignIn\Links\ShowLinkNotWorking;
use App\Http\Controllers\SignIn\Links\ShowLinkRequest;
use App\Http\Controllers\SignIn\Links\ShowLinkSent;
use App\Http\Controllers\SignIn\Links\ShowNewPassword;
use App\Http\Controllers\SignIn\Links\ShowReset;
use App\Http\Controllers\SignIn\Links\ShowUndoAddress;
use App\Http\Controllers\SignIn\Links\UndoAddress;
use App\Support\SignIn\LinkPaths;
use Illuminate\Support\Facades\Route;

Route::get(LinkPaths::LANDING, OpenLink::class)->name('signIn.link');
Route::get(LinkPaths::EMAILED_LINK, ShowEmailedLink::class)->name('signIn.emailedLink');
Route::post(LinkPaths::EMAILED_LINK, PressLink::class)->name('signIn.emailedLink.press');
Route::get(LinkPaths::NEW_PASSWORD, ShowNewPassword::class)->name('signIn.newPassword');
Route::post(LinkPaths::NEW_PASSWORD, SetNewPassword::class)->name('signIn.newPassword.set');
Route::get(LinkPaths::CONFIRM_ADDRESS, ShowConfirmAddress::class)->name('signIn.confirmAddress');
Route::post(LinkPaths::CONFIRM_ADDRESS, ConfirmAddress::class)->name('signIn.confirmAddress.press');
Route::get(LinkPaths::ADDRESS_CONFIRMED, ShowLinkDone::class)->name('signIn.addressConfirmed');
Route::get(LinkPaths::UNDO_ADDRESS, ShowUndoAddress::class)->name('signIn.undoAddress');
Route::post(LinkPaths::UNDO_ADDRESS, UndoAddress::class)->name('signIn.undoAddress.press');
Route::get(LinkPaths::ADDRESS_UNDONE, ShowLinkDone::class)->name('signIn.addressUndone');
Route::get(LinkPaths::CONFIRM_MESSAGE_ADDRESS, ShowConfirmMessageAddress::class)->name('signIn.confirmMessageAddress');
Route::post(LinkPaths::CONFIRM_MESSAGE_ADDRESS, ConfirmMessageAddress::class)->name('signIn.confirmMessageAddress.press');
Route::get(LinkPaths::MESSAGE_ADDRESS_CONFIRMED, ShowLinkDone::class)->name('signIn.messageAddressConfirmed');
Route::get(LinkPaths::RESET, ShowReset::class)->name('signIn.reset');
Route::post(LinkPaths::RESET, AskForLink::class)
    ->defaults('type', RequestSignInLinkRequestType::PasswordReset->value)->defaults('backTo', LinkPaths::RESET)
    ->name('signIn.reset.send');
Route::get(LinkPaths::LINK_REQUEST, ShowLinkRequest::class)->name('signIn.linkRequest.show');
Route::post(LinkPaths::LINK_REQUEST, AskForLink::class)
    ->defaults('type', RequestSignInLinkRequestType::SignIn->value)->defaults('backTo', LinkPaths::LINK_REQUEST)
    ->name('signIn.linkRequest');
Route::get(LinkPaths::LINK_SENT, ShowLinkSent::class)->name('signIn.linkSent');
Route::get(LinkPaths::LINK_NOT_WORKING, ShowLinkNotWorking::class)->name('signIn.linkNotWorking');
