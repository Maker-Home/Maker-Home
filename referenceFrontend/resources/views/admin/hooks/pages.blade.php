{{--
    The three pages of webhooks as one row of links, drawn under each page's header: the menu has one entry,
    Webhooks, for all three. $at is the page it is drawn on: `outgoing`, `deliveries` or `incoming`. A page
    the person lacks the permission for is drawn as a tab that cannot be opened, with the kit's sentence. A
    tab switches in place (<x-tabs>): each page draws its header as the part tabHead, since the three
    differ, marks what is under the strip with <x-tab-panel>, inside which the outgoing webhooks' own strip
    stands as `nested`, and loads the same scripts.
--}}
@use('App\ApiClient\PermissionKey')
@inject('person', 'App\Services\Admin\CurrentPerson')
@php
    $routes = ['outgoing' => 'admin.webhooks', 'deliveries' => 'admin.webhookDeliveries', 'incoming' => 'admin.incomingWebhooks'];
    $disabled = \App\Support\Kit\NoPermission::tabs([
        'admin.webhooks' => PermissionKey::SystemWebhookSubscriptionView,
        'admin.webhookDeliveries' => PermissionKey::SystemWebhookDeliveryView,
        'admin.incomingWebhooks' => PermissionKey::SystemIncomingWebhookView,
    ], $person->holds(...));
@endphp
<x-tabs label="Webhook pages" :tabs="['admin.webhooks' => 'Outgoing', 'admin.webhookDeliveries' => 'Deliveries', 'admin.incomingWebhooks' => 'Incoming']" :current="$routes[$at]"
        :disabled="$disabled" class="mb-3" data-testid="webhookPages" />
