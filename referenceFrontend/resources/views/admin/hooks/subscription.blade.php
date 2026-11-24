{{--
    One outgoing webhook subscription (App\Http\Controllers\Admin\Hooks\ShowWebhookSubscription). Its
    actions lead, in the page's header: its deliveries, and removing it behind an "are you sure". Beside
    the main column what it is sent, each event in words with its name; in the main column the form that
    changes it. Its deliveries, Remove it and the form's submit are each drawn disabled, with the kit's
    sentence, for a person who may not make its call, and the form's fields inside a fieldset disabled
    where $mayChange says they may not change the webhook. The
    form is a page's part and not a modal: a new address answers with the page that shows its new signing
    secret once, so the form is marked shown once (data-mh-shown-once) and is sent as a page of its own.
    Remove it goes on to the list, a page of its own.
--}}
@php
    use App\Support\Admin\IntegrationWords;
    $hookNames = array_map(IntegrationWords::hookName(...), $subscription->hooks);
@endphp
<x-layouts.admin title="Outgoing webhook">
    <x-page-header :title="$subscription->address" :back="route('admin.webhooks')" back-label="Outgoing webhooks" class="text-break">
        @if ($subscription->carriesPersonalData)
            <span class="badge bg-warning-lt">Includes personal data</span>
        @else
            <span class="badge bg-secondary-lt">No personal data: record ids and field names only</span>
        @endif
        <x-slot:actions>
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

    <x-admin.feedback :refusal="$refusal" :notice="$notice" />

    <x-split>
        <x-slot:side>
            <x-card title="What it is sent" id="aboutTitle">
                <dl class="mb-0" data-testid="subscriptionFacts">
                    <dt>Told about</dt>
                    <dd>
                        <ul class="mb-0 ps-3">
                            @foreach ($subscription->hooks as $hook)
                                <li>{{ IntegrationWords::hook($hook) }}</li>
                            @endforeach
                        </ul>
                    </dd>
                    <dt>Added</dt>
                    <dd><x-moment :at="$subscription->createdAt" /></dd>
                    <dt>Changed</dt>
                    <dd><x-moment :at="$subscription->updatedAt" /></dd>
                    <dt>Last delivered</dt>
                    <dd class="mb-0"><x-moment :at="$subscription->lastDeliveredAt" /></dd>
                </dl>
            </x-card>
        </x-slot:side>
        <x-card title="Edit" id="changeTitle">
            <form method="post" action="{{ route('admin.webhooks.change', ['webhookSubscriptionId' => $subscription->id]) }}" data-mh-shown-once data-testid="changeSubscriptionForm" novalidate>
                @csrf
                @method('PATCH')
                <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), null, $subscription->etag)" />
                <fieldset {{ $mayChange ? '' : 'disabled' }}>
                    <input type="hidden" name="drawn[address]" value="{{ $subscription->address }}">
                    <input type="hidden" name="drawn[hooks]" value="{{ implode(' ', $hookNames) }}">
                    <input type="hidden" name="drawn[carriesPersonalData]" value="{{ $subscription->carriesPersonalData ? '1' : '0' }}">
                    @include('admin.hooks.hookChoices', ['address' => old('address', $subscription->address), 'chosen' => array_values(array_filter((array) old('hooks', $hookNames), is_string(...))), 'carries' => old('carriesPersonalData', $subscription->carriesPersonalData ? '1' : '0') === '1'])
                    <p class="text-secondary">A new URL gets a new signing secret, shown once. You may be asked to confirm it is you.</p>
                    <x-permitted-action operation="changeWebhookSubscription" label="Save the webhook" testid="saveSubscription">
                        <button type="submit" class="btn btn-primary" data-testid="saveSubscription">Save the webhook</button>
                    </x-permitted-action>
                </fieldset>
            </form>
        </x-card>
    </x-split>
</x-layouts.admin>
