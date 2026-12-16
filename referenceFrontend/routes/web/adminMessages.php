<?php

/*
 * The admin screens of the messages sent (docs/design.md MSG-8, ADM-1), under /admin/messages behind the sign-in
 * door: the Messages page, every message sent to a person, and one message as it was sent, which a row opens in
 * the window. Whether the person may read them is the API's answer.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Messages\ListMessages;
use App\Http\Controllers\Admin\Messages\ShowMessage;
use App\Http\Middleware\RequireSignIn;
use App\Support\Ids;
use Illuminate\Support\Facades\Route;

$id = Ids::PATTERN;

Route::prefix('admin/messages')->middleware(RequireSignIn::ALIAS)->name('admin.messages.')->group(function () use ($id): void {
    Route::get('/', ListMessages::class)->name('index');
    Route::get('/{messageId}', ShowMessage::class)->where('messageId', $id)->name('show');
});
