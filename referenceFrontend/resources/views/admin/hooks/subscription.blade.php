{{--
    One outgoing webhook subscription, a page that is its form under its head, with Delete in More (INT-8,
    ADM-1). $steps is the way back and the stepping, $saveWhyOff why Save is drawn disabled, $etag its
    version tag, $fieldsOpen whether the fields are open, $refusal the form's refusal, and $kept the page it was
    opened from, which every address of the page keeps and the form carries as a hidden field, so it survives
    the dialog that confirms it is you. The URL and the sessions are sent as drawn, so a form sent unchanged
    sends nothing. A new URL answers with the page that shows the new signing secret once, so the form is marked
    shown once, always sent as a page of its own and never in place, and the page says so over the fields;
    Delete, which says what stops, is sent as a page of its own too, since it goes on to where the page was
    opened from or to the list. The link to its deliveries is drawn disabled with the kit's words for a person
    who may not read them. After a refusal what was typed is put back, each field the API names is marked and
    the head starts with its changes not saved; a refusal of Delete is the page's notice.
--}}
@use('App\Http\Controllers\Admin\Hooks\ShowWebhookSubscription')
@use('App\Support\Admin\IntegrationWords')
@use('App\Support\Admin\Lists\ListUrl')
@use('App\Support\Admin\RecordTags')
@php
    $hookNames = array_map(IntegrationWords::hookName(...), $subscription->hooks);
    $typed = old('url') !== null;
@endphp
<x-layouts.admin :title="$subscription->url">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="$subscription->url" :steps="$steps" part="subscriptionHead" :form="ShowWebhookSubscription::FORM_ID" :save-why-off="$saveWhyOff"
                   :discard="route('admin.webhooks.show', ['webhookSubscriptionId' => $subscription->id, ...$kept])" :redraw="ShowWebhookSubscription::DETAILS" :changed="$typed">
        <x-slot:actions>
            <x-permitted-action item operation="removeWebhookSubscription" label="Delete" testid="removeSubscription">
                <x-confirm-action item id="removeSubscription" testid="removeSubscription" label="Delete" title="Delete this webhook?" confirm="Delete" method="delete" page
                                  :action="route('admin.webhooks.remove', ['webhookSubscriptionId' => $subscription->id, ...$kept])"
                                  :etag="RecordTags::forForm(request(), null, $subscription->etag)">
                    <p class="mb-0">Nothing more is sent to {{ $subscription->url }}.</p>
                </x-confirm-action>
            </x-permitted-action>
        </x-slot:actions>
    </x-record-head>
    <div class="mh-record">
        <div id="subscriptionDetails" data-mh-part>
            <form id="{{ ShowWebhookSubscription::FORM_ID }}" class="mh-record__form" method="post" action="{{ route('admin.webhooks.change', ['webhookSubscriptionId' => $subscription->id, ...$kept]) }}"
                  data-mh-shown-once data-testid="subscriptionForm" novalidate>
                @csrf
                @method('PATCH')
                <x-record-tag :etag="$etag" />
                @if (isset($kept[ListUrl::FIELD]))
                    <input type="hidden" name="{{ ListUrl::FIELD }}" value="{{ $kept[ListUrl::FIELD] }}">
                @endif
                <input type="hidden" name="drawn[url]" value="{{ $subscription->url }}">
                <input type="hidden" name="drawn[hooks]" value="{{ implode(' ', $hookNames) }}">
                @if ($refusal !== null)
                    <div class="mh-record__refusal" data-testid="subscriptionRefused"><x-refusal :refusal="$refusal" /></div>
                @endif
                <x-record-section id="subscriptionSection" title="Webhook" card testid="sectionSubscription">
                    <fieldset @disabled(! $fieldsOpen) data-testid="subscriptionFields">
                        @if ($saveWhyOff !== null)
                            <div class="form-hint mb-3" data-testid="subscriptionNoPermission">{{ $saveWhyOff }}</div>
                        @else
                            <div class="form-hint mb-3" data-testid="subscriptionSaveLine">A new URL gets a new signing secret, shown once. You may be asked to confirm it is you.</div>
                        @endif
                        @include('admin.hooks.hookChoices', [
                            'url' => old('url', $subscription->url),
                            'chosen' => array_values(array_filter((array) old('hooks', $hookNames), is_string(...))),
                        ])
                    </fieldset>
                    <dl class="row mb-3" data-testid="subscriptionFacts">
                        <dt class="col-5">Added</dt>
                        <dd class="col-7"><x-moment :at="$subscription->createdAt" /></dd>
                        <dt class="col-5">Changed</dt>
                        <dd class="col-7"><x-moment :at="$subscription->updatedAt" /></dd>
                        <dt class="col-5">Last delivered</dt>
                        <dd class="col-7"><x-moment :at="$subscription->lastDeliveredAt" /></dd>
                    </dl>
                    <x-button :href="route('admin.webhookDeliveries', ['webhookSubscriptionId' => $subscription->id])" testid="subscriptionDeliveries" operation="listWebhookDeliveries">See its deliveries</x-button>
                </x-record-section>
            </form>
        </div>
    </div>
</x-layouts.admin>
