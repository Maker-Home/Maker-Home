<?php

/*
 * The admin screens of blasts (docs/design.md MSG-4, MSG-5, MSG-7, MSG-8), under /admin/blasts behind the
 * sign-in door: the list, the form that makes or changes one, a blast's page with its preview, its tests,
 * the window that sends it, its cancel and its delete. Whether the person may use them is the API's
 * answer. The send asks for a recent reauthentication, and its form is sent again after it.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Blasts\CancelBlastSend;
use App\Http\Controllers\Admin\Blasts\ListBlasts;
use App\Http\Controllers\Admin\Blasts\PreviewBlast;
use App\Http\Controllers\Admin\Blasts\RemoveBlast;
use App\Http\Controllers\Admin\Blasts\SaveBlast;
use App\Http\Controllers\Admin\Blasts\SendBlast;
use App\Http\Controllers\Admin\Blasts\SendBlastTest;
use App\Http\Controllers\Admin\Blasts\ShowBlast;
use App\Http\Controllers\Admin\Blasts\ShowBlastForm;
use App\Http\Controllers\Admin\Blasts\ShowSendBlast;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

$id = '[A-Za-z0-9]{22,64}';

Route::prefix('admin/blasts')->middleware(RequireSignIn::ALIAS)->name('admin.blasts.')->group(function () use ($id): void {
    Route::get('/', ListBlasts::class)->name('index');
    Route::get('/new', ShowBlastForm::class)->name('create');
    Route::post('/', SaveBlast::class)->name('store');
    Route::get('/{blastId}', ShowBlast::class)->where('blastId', $id)->name('show');
    Route::get('/{blastId}/edit', ShowBlastForm::class)->where('blastId', $id)->name('edit');
    Route::patch('/{blastId}', SaveBlast::class)->where('blastId', $id)->name('change');
    Route::delete('/{blastId}', RemoveBlast::class)->where('blastId', $id)->name('remove');
    Route::post('/{blastId}/previews', PreviewBlast::class)->where('blastId', $id)->name('preview');
    Route::post('/{blastId}/tests', SendBlastTest::class)->where('blastId', $id)->name('test');
    Route::get('/{blastId}/send', ShowSendBlast::class)->where('blastId', $id)->name('send');
    Route::put('/{blastId}/send', SendBlast::class)->where('blastId', $id)->name('order');
    Route::delete('/{blastId}/send', CancelBlastSend::class)->where('blastId', $id)->name('cancel');
});
