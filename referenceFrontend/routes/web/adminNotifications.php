<?php

/*
 * The admin screens for the catalogue of notifications (docs/design.md NTF-1, MSG-2, MSG-8), under
 * /admin/notifications behind the sign-in door: the catalogue, and a notification's page, which is its form,
 * saved at its own address (a POST, so a Preview in More sends the same form to the previews, with no method of
 * the form's own), with its previews and tests. Whether the person may use them is the API's answer. A key is
 * one segment of the path, and no other route stands beside it under /admin/notifications, so no word of the
 * path can be taken for a key. A notification's Enable and Disable stand under its key. Enable all and
 * Disable all of a group of notifications stand under /admin/notification-groups, each group one segment of
 * the path.
 */

declare(strict_types=1);

use App\ApiClient\NotificationGroup;
use App\Http\Controllers\Admin\Notifications\ChangeNotification;
use App\Http\Controllers\Admin\Notifications\DisableNotification;
use App\Http\Controllers\Admin\Notifications\DisableNotificationGroup;
use App\Http\Controllers\Admin\Notifications\EnableNotification;
use App\Http\Controllers\Admin\Notifications\EnableNotificationGroup;
use App\Http\Controllers\Admin\Notifications\PreviewNotification;
use App\Http\Controllers\Admin\Notifications\SendNotificationTest;
use App\Http\Controllers\Admin\Notifications\ShowNotification;
use App\Http\Controllers\Admin\Notifications\ShowNotifications;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/notifications')->middleware(RequireSignIn::ALIAS)->name('admin.notifications')->group(function (): void {
    $notificationKey = '[a-z][A-Za-z]*(\.[a-z][A-Za-z]*)*';
    Route::get('/', ShowNotifications::class)->name('');
    Route::get('/{notificationKey}', ShowNotification::class)->where('notificationKey', $notificationKey)->name('.show');
    Route::post('/{notificationKey}', ChangeNotification::class)->where('notificationKey', $notificationKey)->name('.change');
    Route::post('/{notificationKey}/previews', PreviewNotification::class)->where('notificationKey', $notificationKey)->name('.preview');
    Route::post('/{notificationKey}/tests', SendNotificationTest::class)->where('notificationKey', $notificationKey)->name('.test');
    Route::post('/{notificationKey}/enable', EnableNotification::class)->where('notificationKey', $notificationKey)->name('.enable');
    Route::post('/{notificationKey}/disable', DisableNotification::class)->where('notificationKey', $notificationKey)->name('.disable');
});

Route::prefix('admin/notification-groups')->middleware(RequireSignIn::ALIAS)->name('admin.notificationGroups')->group(function (): void {
    $group = implode('|', array_map(static fn (NotificationGroup $group): string => $group->value, NotificationGroup::cases()));
    Route::post('/{group}/enable', EnableNotificationGroup::class)->where('group', $group)->name('.enable');
    Route::post('/{group}/disable', DisableNotificationGroup::class)->where('group', $group)->name('.disable');
});
