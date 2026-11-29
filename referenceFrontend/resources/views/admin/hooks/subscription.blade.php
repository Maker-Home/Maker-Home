{{--
    One outgoing webhook subscription, a page that is its form (App\Http\Controllers\Admin\Hooks\ShowWebhookSubscription,
    INT-8, ADM-1, D317). Under its head (<x-record-head>, the part #subscriptionHead), which stays in view: the
    way back and stepping ($steps), its URL, and in the head's line whether its messages carry personal data,
    in its tone; Save, which sends the form, with Discard and "Unsaved changes", drawn disabled with $saveWhyOff
    where the person may not change it (changeWebhookSubscription); and More, which holds Remove the webhook, an
    "are you sure" box that says what stops and carries the subscription's version tag as it was read, sent as
    a page of its own (page), since it goes on to where the page was opened from, or to the list; it is drawn
    disabled with the kit's sentence for a person who may not make its call. Every address of the page that
    comes back to it keeps where it was opened from ($kept).

    The part #subscriptionDetails holds the form (#subscriptionForm, PATCH to the page's own address), with
    $etag, the place it was opened from as a hidden field, so it survives the dialog that confirms it is you,
    and in hidden fields the URL, the events and the personal-data tick as drawn (`drawn[...]`), so a form sent
    unchanged sends nothing. A new URL answers with the page that shows its new signing secret once, so the
    form is marked shown once (data-mh-shown-once): the script leaves it to the browser, and it is always sent
    as a page of its own, never in place; the page says so over the fields. It is one section, so the head draws
    no links: the fields (admin.hooks.hookChoices), open where $fieldsOpen, the personal-data tick drawn disabled
    with the kit's words where $exportNotPermitted and it is unticked, and open with a line that says what is
    true where it is ticked; then when it was added, changed and last delivered to, as
    text, and the link to its deliveries (listWebhookDeliveries), drawn disabled with the kit's words for a
    person who may not read them. After a refusal, said under the head, what was typed is put back, each field
    the API names is marked, and the head starts with its changes not saved.
--}}
@use('App\Http\Controllers\Admin\Hooks\ShowWebhookSubscription')
@use('App\Support\Admin\IntegrationWords')
@use('App\Support\Admin\Lists\ListAddress')
@use('App\Support\Admin\RecordTags')
@php
    $hookNames = array_map(IntegrationWords::hookName(...), $subscription->hooks);
    $typed = old('address') !== null;
    $tone = $subscription->carriesPersonalData ? 'warning' : 'neutral';
@endphp
<x-notices.from every-refusal />
<x-layouts.admin :title="$subscription->address">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="$subscription->address" :steps="$steps" part="subscriptionHead" :tone="$tone" :form="ShowWebhookSubscription::FORM_ID" :save-why-off="$saveWhyOff"
                   :discard="route('admin.webhooks.show', ['webhookSubscriptionId' => $subscription->id, ...$kept])" :redraw="ShowWebhookSubscription::DETAILS" :changed="$typed">
        <x-slot:line>
            <x-status :tone="$tone" data-testid="subscriptionPersonalData">{{ $subscription->carriesPersonalData ? 'Includes personal data' : 'No personal data: record ids and field names only' }}</x-status>
        </x-slot:line>
        <x-slot:actions>
            <x-permitted-action item operation="removeWebhookSubscription" label="Remove the webhook" testid="removeSubscription">
                <x-confirm-action item id="removeSubscription" testid="removeSubscription" label="Remove the webhook" title="Remove this webhook?" confirm="Remove it" method="delete" page
                                  :action="route('admin.webhooks.remove', ['webhookSubscriptionId' => $subscription->id, ...$kept])"
                                  :etag="RecordTags::forForm(request(), null, $subscription->etag)">
                    <p class="mb-0">Nothing more is sent to {{ $subscription->address }}.</p>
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
                @if (isset($kept[ListAddress::FIELD]))
                    <input type="hidden" name="{{ ListAddress::FIELD }}" value="{{ $kept[ListAddress::FIELD] }}">
                @endif
                <input type="hidden" name="drawn[address]" value="{{ $subscription->address }}">
                <input type="hidden" name="drawn[hooks]" value="{{ implode(' ', $hookNames) }}">
                <input type="hidden" name="drawn[carriesPersonalData]" value="{{ $subscription->carriesPersonalData ? '1' : '0' }}">
                <x-record-section id="subscriptionSection" title="Webhook" card testid="sectionSubscription">
                    <fieldset @disabled(! $fieldsOpen) data-testid="subscriptionFields">
                        @if ($saveWhyOff !== null)
                            <div class="form-hint mb-3" data-testid="subscriptionNoPermission">{{ $saveWhyOff }}</div>
                        @else
                            <div class="form-hint mb-3" data-testid="subscriptionSaveLine">A new URL gets a new signing secret, shown once. You may be asked to confirm it is you.</div>
                        @endif
                        @include('admin.hooks.hookChoices', [
                            'address' => old('address', $subscription->address),
                            'chosen' => array_values(array_filter((array) old('hooks', $hookNames), is_string(...))),
                            'carries' => old('carriesPersonalData', $subscription->carriesPersonalData ? '1' : '0') === '1',
                            'exportNotPermitted' => $exportNotPermitted,
                            'fieldsOpen' => $fieldsOpen,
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
