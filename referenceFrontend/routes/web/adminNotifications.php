<?php

/*
 * The admin screens for the catalogue of notifications (docs/design.md NTF-1, MSG-2, MSG-8), under
 * /admin/notifications behind the sign-in door: the catalogue, and a notification's page, which is its form,
 * saved at its own address (a POST, so a Preview in More sends the same form to the previews, with no method of
 * the form's own), with its previews and tests. Whether the person may use them is the API's answer. A key is
 * one segment of the path, and no other route stands beside it under /admin/notifications, so no word of the
 * path can be taken for a key. Enable and Disable of a group of notifications stand under
 * /admin/notification-groups, each group one segment of the path.
 */

declare(strict_types=1);

use App\ApiClient\NotificationGroup;
use App\Http\Controllers\Admin\Notifications\ChangeNotification;
use App\Http\Controllers\Admin\Notifications\PreviewNotification;
use App\Http\Controllers\Admin\Notifications\SendNotificationTest;
use App\Http\Controllers\Admin\Notifications\ShowNotification;
use App\Http\Controllers\Admin\Notifications\ShowNotifications;
use App\Http\Controllers\Admin\Notifications\SwitchNotificationGroup;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/notifications')->middleware(RequireSignIn::ALIAS)->name('admin.notifications')->group(function (): void {
    $notificationKey = '[a-z][A-Za-z]*(\.[a-z][A-Za-z]*)*';
    Route::get('/', ShowNotifications::class)->name('');
    Route::get('/{notificationKey}', ShowNotification::class)->where('notificationKey', $notificationKey)->name('.show');
    Route::post('/{notificationKey}', ChangeNotification::class)->where('notificationKey', $notificationKey)->name('.change');
    Route::post('/{notificationKey}/previews', PreviewNotification::class)->where('notificationKey', $notificationKey)->name('.preview');
    Route::post('/{notificationKey}/tests', SendNotificationTest::class)->where('notificationKey', $notificationKey)->name('.test');
});

Route::post('admin/notification-groups/{group}', SwitchNotificationGroup::class)->middleware(RequireSignIn::ALIAS)
    ->where('group', implode('|', array_map(static fn (NotificationGroup $group): string => $group->value, NotificationGroup::cases())))
    ->name('admin.notificationGroups.switch');
