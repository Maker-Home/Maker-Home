{{--
    The three pages of webhooks as one row of links, drawn under each page's header: the menu has one entry,
    Webhooks, for all three. $at is the page it is drawn on: `outgoing`, `deliveries` or `incoming`. A page
    whose list the person may not read is drawn as a tab that cannot be opened, with the kit's sentence. A
    tab switches in place (<x-tabs>): each page draws its header as the part tabHead, since the three
    differ, marks what is under the strip with <x-tab-panel>, inside which the outgoing webhooks' own strip
    stands as `nested`, and loads the same scripts.
--}}
@inject('person', 'App\Services\Admin\CurrentPerson')
@php
    $routes = ['outgoing' => 'admin.webhooks', 'deliveries' => 'admin.webhookDeliveries', 'incoming' => 'admin.incomingWebhooks'];
    $disabled = array_map(static fn (string $operation): string => \App\Support\Kit\NoPermission::WORDS, array_filter([
        'admin.webhooks' => 'listWebhookSubscriptions',
        'admin.webhookDeliveries' => 'listWebhookDeliveries',
        'admin.incomingWebhooks' => 'listIncomingWebhooks',
    ], static fn (string $operation): bool => ! $person->mayCall($operation)));
@endphp
<x-tabs label="Webhook pages" :tabs="['admin.webhooks' => 'Outgoing', 'admin.webhookDeliveries' => 'Deliveries', 'admin.incomingWebhooks' => 'Incoming']" :current="$routes[$at]"
        :disabled="$disabled" class="mb-3" data-testid="webhookPages" />
