{{--
    The one form that changes an outgoing webhook subscription
    (App\Http\Controllers\Admin\Hooks\ShowWebhookSubscriptionForm): its URL, the events it is told of and
    whether it carries personal data (admin.hooks.hookChoices), each carrying the value the page drew it
    with (`drawn[...]`), so only what the person changes is sent, and the subscription's version tag as the
    page read it (App\Support\Admin\RecordTags). A form's own page (<x-modal-page>), which Edit in the head
    of the subscription's page opens in a modal. A new URL answers with the page that shows its new signing
    secret once, so the form is marked shown once (data-mh-shown-once) and is always sent as a page of its
    own. A refusal draws it again here with what was sent. Its fields and Save are drawn disabled, with the
    kit's sentence, for a person who may not change the webhook ($mayChange).
--}}
@php
    $hookNames = array_map(\App\Support\Admin\IntegrationWords::hookName(...), $subscription->hooks);
@endphp
<x-layouts.admin title="Edit the webhook" width="full">
    <x-modal-page title="Edit the webhook" id="subscription" testid="changeSubscriptionForm" save="Save" method="patch" width="full" shownOnce
                  :back="route('admin.webhooks.show', ['webhookSubscriptionId' => $subscription->id])"
                  :action="route('admin.webhooks.change', ['webhookSubscriptionId' => $subscription->id])"
                  :refusal="$refusal" :etag="\App\Support\Admin\RecordTags::forForm(request(), null, $subscription->etag)"
                  :saveDisabled="$mayChange ? null : \App\Support\Kit\NoPermission::WORDS">
        <x-slot:line>{{ $subscription->address }}. A new URL gets a new signing secret, shown once. You may be asked to confirm it is you.</x-slot:line>
        <fieldset {{ $mayChange ? '' : 'disabled' }}>
            <input type="hidden" name="drawn[address]" value="{{ $subscription->address }}">
            <input type="hidden" name="drawn[hooks]" value="{{ implode(' ', $hookNames) }}">
            <input type="hidden" name="drawn[carriesPersonalData]" value="{{ $subscription->carriesPersonalData ? '1' : '0' }}">
            @include('admin.hooks.hookChoices', ['address' => old('address', $subscription->address), 'chosen' => array_values(array_filter((array) old('hooks', $hookNames), is_string(...))), 'carries' => old('carriesPersonalData', $subscription->carriesPersonalData ? '1' : '0') === '1'])
        </fieldset>
    </x-modal-page>
</x-layouts.admin>
