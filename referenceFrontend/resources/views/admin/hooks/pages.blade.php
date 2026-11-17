{{--
    The three pages of webhooks as one row of links, drawn under each page's header: the menu has one entry,
    Webhooks, for all three. $at is the page it is drawn on: `outgoing`, `deliveries` or `incoming`. A link is
    drawn only for a page the person may open.
--}}
@use('App\ApiClient\PermissionKey')
@inject('person', 'App\Services\Admin\CurrentPerson')
@php
    $pages = [
        'outgoing' => ['Outgoing', 'admin.webhooks', PermissionKey::SystemWebhookSubscriptionView],
        'deliveries' => ['Deliveries', 'admin.webhookDeliveries', PermissionKey::SystemWebhookDeliveryView],
        'incoming' => ['Incoming', 'admin.incomingWebhooks', PermissionKey::SystemIncomingWebhookView],
    ];
@endphp
<nav class="btn-list mb-3" aria-label="Webhook pages" data-testid="webhookPages">
    @foreach ($pages as $key => [$label, $routeName, $permission])
        @if ($key === $at || $person->holds($permission))
            <a @class(['btn', 'btn-primary' => $key === $at, 'btn-outline-secondary' => $key !== $at]) href="{{ route($routeName) }}" @if ($key === $at) aria-current="page" @endif>{{ $label }}</a>
        @endif
    @endforeach
</nav>
