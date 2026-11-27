<?php

/*
 * The admin screens for hooks and webhooks (docs/design.md ADM-5, INT-8, INT-9, OPS-13), behind the
 * sign-in door: the outgoing subscriptions under /admin/webhooks, their delivery log under
 * /admin/webhookDeliveries and the stored incoming calls under /admin/incomingWebhooks, where a failed
 * call can be processed again or given up. Whether the
 * person may use them is the API's answer. A form that asks for a reauthentication is offered to send again
 * once it is given (App\Services\Admin\Reauthentications).
 */

declare(strict_types=1);

use App\Http\Controllers\Admin\Hooks\AddWebhookSubscription;
use App\Http\Controllers\Admin\Hooks\ChangeWebhookSubscription;
use App\Http\Controllers\Admin\Hooks\RefuseIncomingWebhook;
use App\Http\Controllers\Admin\Hooks\RemoveWebhookSubscription;
use App\Http\Controllers\Admin\Hooks\ReplayIncomingWebhook;
use App\Http\Controllers\Admin\Hooks\ReplayWebhookDelivery;
use App\Http\Controllers\Admin\Hooks\ShowIncomingWebhook;
use App\Http\Controllers\Admin\Hooks\ShowIncomingWebhooks;
use App\Http\Controllers\Admin\Hooks\ShowNewWebhookSubscription;
use App\Http\Controllers\Admin\Hooks\ShowWebhookDeliveries;
use App\Http\Controllers\Admin\Hooks\ShowWebhookDelivery;
use App\Http\Controllers\Admin\Hooks\ShowWebhookSubscription;
use App\Http\Controllers\Admin\Hooks\ShowWebhookSubscriptionForm;
use App\Http\Controllers\Admin\Hooks\ShowWebhookSubscriptions;
use App\Http\Middleware\RequireSignIn;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->middleware(RequireSignIn::ALIAS)->name('admin.')->group(function (): void {
    Route::get('/webhooks', ShowWebhookSubscriptions::class)->name('webhooks');
    Route::get('/webhooks/new', ShowNewWebhookSubscription::class)->name('webhooks.new');
    Route::post('/webhooks', AddWebhookSubscription::class)->name('webhooks.add');
    Route::get('/webhooks/{webhookSubscriptionId}', ShowWebhookSubscription::class)->name('webhooks.show');
    Route::get('/webhooks/{webhookSubscriptionId}/edit', ShowWebhookSubscriptionForm::class)->name('webhooks.edit');
    Route::patch('/webhooks/{webhookSubscriptionId}', ChangeWebhookSubscription::class)->name('webhooks.change');
    Route::delete('/webhooks/{webhookSubscriptionId}', RemoveWebhookSubscription::class)->name('webhooks.remove');

    Route::get('/webhookDeliveries', ShowWebhookDeliveries::class)->name('webhookDeliveries');
    Route::get('/webhookDeliveries/{webhookDeliveryId}', ShowWebhookDelivery::class)->name('webhookDeliveries.show');
    Route::post('/webhookDeliveries/{webhookDeliveryId}/replays', ReplayWebhookDelivery::class)->name('webhookDeliveries.replay');

    Route::get('/incomingWebhooks', ShowIncomingWebhooks::class)->name('incomingWebhooks');
    Route::get('/incomingWebhooks/{incomingWebhookId}', ShowIncomingWebhook::class)->name('incomingWebhooks.show');
    Route::post('/incomingWebhooks/{incomingWebhookId}/replays', ReplayIncomingWebhook::class)->name('incomingWebhooks.replay');
    Route::post('/incomingWebhooks/{incomingWebhookId}/refusals', RefuseIncomingWebhook::class)->name('incomingWebhooks.refuse');
});
