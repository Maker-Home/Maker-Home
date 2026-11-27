{{--
    One outgoing webhook subscription (App\Http\Controllers\Admin\Hooks\ShowWebhookSubscription), read-only:
    what its form holds, in its order (its URL, the events it is told of, each in words, and whether it
    carries personal data), then when it was added, changed and last delivered. In the page's header: Edit,
    which opens the one form that changes it (admin.hooks.subscriptionEdit) in a modal, its deliveries, and
    Remove it behind an "are you sure". The form's answer may show a new signing secret once, so it is
    always sent as a page of its own, and Edit is marked a page (data-mh-page): nothing of this page is
    redrawn in place. Remove it goes on to the list, a page of its own. Each is drawn disabled, with the
    kit's sentence, for a person who may not make its call.
--}}
@php
    use App\Support\Admin\IntegrationWords;
@endphp
<x-notices.from every-refusal />
<x-layouts.admin title="Outgoing webhook">
    <x-page-header :title="$subscription->address" :back="route('admin.webhooks')" back-label="Outgoing webhooks" class="text-break">
        @if ($subscription->carriesPersonalData)
            <span class="badge bg-warning-lt">Includes personal data</span>
        @else
            <span class="badge bg-secondary-lt">No personal data: record ids and field names only</span>
        @endif
        <x-slot:actions>
            <x-button variant="primary" :href="route('admin.webhooks.edit', ['webhookSubscriptionId' => $subscription->id])" modal data-mh-page operation="changeWebhookSubscription" testid="editSubscription">Edit</x-button>
            <x-permitted-action operation="listWebhookDeliveries" label="Its deliveries" testid="subscriptionDeliveries">
                <a class="btn btn-outline-primary" href="{{ route('admin.webhookDeliveries', ['webhookSubscriptionId' => $subscription->id]) }}" data-testid="subscriptionDeliveries">Its deliveries</a>
            </x-permitted-action>
            <x-permitted-action operation="removeWebhookSubscription" label="Remove it" testid="removeSubscriptionForm">
                <x-confirm-action id="removeSubscription" testid="removeSubscriptionForm" label="Remove it" title="Remove this webhook?" confirm="Remove it" :action="route('admin.webhooks.remove', ['webhookSubscriptionId' => $subscription->id])" method="delete" page
                                  :etag="\App\Support\Admin\RecordTags::forForm(request(), null, $subscription->etag)">
                    <p class="mb-0">Nothing more is sent to {{ $subscription->address }}.</p>
                </x-confirm-action>
            </x-permitted-action>
        </x-slot:actions>
    </x-page-header>


    <x-card title="Webhook" id="subscriptionTitle" testid="subscriptionRead">
        <dl class="mb-0" data-testid="subscriptionFacts">
            <dt>URL</dt>
            <dd class="text-break" data-testid="subscriptionAddress">{{ $subscription->address }}</dd>
            <dt>Told about</dt>
            <dd>
                <ul class="mb-0 ps-3">
                    @foreach ($subscription->hooks as $hook)
                        <li>{{ IntegrationWords::hook($hook) }}</li>
                    @endforeach
                </ul>
            </dd>
            <dt>Personal data</dt>
            <dd data-testid="subscriptionPersonalData">{{ $subscription->carriesPersonalData ? 'Included' : 'Not included: record ids and field names only' }}</dd>
            <dt>Added</dt>
            <dd><x-moment :at="$subscription->createdAt" /></dd>
            <dt>Changed</dt>
            <dd><x-moment :at="$subscription->updatedAt" /></dd>
            <dt>Last delivered</dt>
            <dd class="mb-0"><x-moment :at="$subscription->lastDeliveredAt" /></dd>
        </dl>
    </x-card>
</x-layouts.admin>
