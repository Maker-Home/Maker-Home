<?php

/*
 * The pages of an emailed link (docs/design.md API-13, SEC-14, SEC-16, SEC-20, SEC-32, MEM-21, D199): where
 * every link of the server's sign-in pages lands, whatever its type, which with no secret is the page of a
 * sign-in link, with its press; the password a set-up or reset link sets; the press of a link that confirms a
 * new sign-in address, undoes a change of it or confirms an address for messages; and the request for a reset
 * link and for a sign-in link. A result has no address of its own: each page draws what its press did, kept
 * for one request, and a link that does not work is said so where it stands. None is behind the signed-in
 * door: the browser that opens a link, or asks for one, is often signed in as nobody. The paths are
 * App\Support\SignIn\LinkPaths, by which other parts of the frontend reach these pages.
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
use App\Http\Controllers\SignIn\Links\ShowLinkRequest;
use App\Http\Controllers\SignIn\Links\ShowNewPassword;
use App\Http\Controllers\SignIn\Links\ShowReset;
use App\Http\Controllers\SignIn\Links\ShowUndoAddress;
use App\Http\Controllers\SignIn\Links\UndoAddress;
use App\Support\SignIn\LinkPaths;
use Illuminate\Support\Facades\Route;

Route::get(LinkPaths::LANDING, OpenLink::class)->name('signIn.link');
Route::post(LinkPaths::LANDING, PressLink::class)->name('signIn.link.press');
Route::get(LinkPaths::NEW_PASSWORD, ShowNewPassword::class)->name('signIn.newPassword');
Route::post(LinkPaths::NEW_PASSWORD, SetNewPassword::class)->name('signIn.newPassword.set');
Route::get(LinkPaths::CONFIRM_ADDRESS, ShowConfirmAddress::class)->name('signIn.confirmAddress');
Route::post(LinkPaths::CONFIRM_ADDRESS, ConfirmAddress::class)->name('signIn.confirmAddress.press');
Route::get(LinkPaths::UNDO_ADDRESS, ShowUndoAddress::class)->name('signIn.undoAddress');
Route::post(LinkPaths::UNDO_ADDRESS, UndoAddress::class)->name('signIn.undoAddress.press');
Route::get(LinkPaths::CONFIRM_MESSAGE_ADDRESS, ShowConfirmMessageAddress::class)->name('signIn.confirmMessageAddress');
Route::post(LinkPaths::CONFIRM_MESSAGE_ADDRESS, ConfirmMessageAddress::class)->name('signIn.confirmMessageAddress.press');
Route::get(LinkPaths::RESET, ShowReset::class)->name('signIn.reset');
Route::post(LinkPaths::RESET, AskForLink::class)
    ->defaults('type', RequestSignInLinkRequestType::PasswordReset->value)->defaults('backTo', LinkPaths::RESET)
    ->name('signIn.reset.send');
Route::get(LinkPaths::LINK_REQUEST, ShowLinkRequest::class)->name('signIn.linkRequest.show');
Route::post(LinkPaths::LINK_REQUEST, AskForLink::class)
    ->defaults('type', RequestSignInLinkRequestType::SignIn->value)->defaults('backTo', LinkPaths::LINK_REQUEST)
    ->name('signIn.linkRequest');
