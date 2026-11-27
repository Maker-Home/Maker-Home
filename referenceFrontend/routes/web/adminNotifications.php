<?php

/*
 * The admin screens for the catalogue of notifications (docs/design.md NTF-1, MSG-2, MSG-8), under
 * /admin/notifications behind the sign-in door. Whether the person may use them is the API's answer.
 * The wording form is offered to send again after a reauthentication; its preview button posts the same form
 * to the preview.
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Notifications\ChangeNotification;
use App\Http\Controllers\Admin\Notifications\PreviewNotification;
use App\Http\Controllers\Admin\Notifications\SendNotificationTest;
use App\Http\Controllers\Admin\Notifications\ShowNotification;
use App\Http\Controllers\Admin\Notifications\ShowNotificationForm;
use App\Http\Controllers\Admin\Notifications\ShowNotifications;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/notifications')->middleware(RequireSignIn::ALIAS)->name('admin.notifications')->group(function (): void {
    Route::get('/', ShowNotifications::class)->name('');
    Route::get('/{notificationKey}', ShowNotification::class)->name('.show');
    Route::get('/{notificationKey}/edit', ShowNotificationForm::class)->name('.edit');
    Route::post('/{notificationKey}/wording', ChangeNotification::class)->name('.change');
    Route::post('/{notificationKey}/previews', PreviewNotification::class)->name('.preview');
    Route::post('/{notificationKey}/tests', SendNotificationTest::class)->name('.test');
});
