{{--
    The form that adds an outgoing webhook subscription (App\Http\Controllers\Admin\Hooks\ShowNewWebhookSubscription):
    its URL, the events it is told of and whether it carries personal data (admin.hooks.hookChoices). It is a
    form's own page (<x-modal-page>), which Add a webhook on the list opens in a modal, and a page of its own
    with script off. It posts to its own address, so the dialog that confirms it is you, and a refusal with
    what was typed, come back to this form. What it answers is the page that shows the signing secret once,
    so the form is marked shown once (data-mh-shown-once): the script leaves it to the browser, and it is
    always sent as a page of its own, never drawn in the modal. It sends no idempotency key, since a kept
    answer would keep the secret. The fields and Add the webhook are drawn disabled with the kit's sentence
    for a person who may not add one (where not $fieldsOpen), and the personal-data tick for a person known not to hold
    the permission to export personal data ($exportNotPermitted).
--}}
<x-layouts.admin title="Add an outgoing webhook" width="reading">
    <x-modal-page title="Add an outgoing webhook" id="newSubscription" testid="newSubscriptionForm" save="Add the webhook" shownOnce
                  :back="route('admin.webhooks')"
                  :action="route('admin.webhooks.add')"
                  :refusal="$refusal"
                  :saveDisabled="$fieldsOpen ? null : \App\Support\Kit\NoPermission::WORDS">
        <x-slot:line>The signing secret is shown once, on the next page. You may be asked to confirm it is you.</x-slot:line>
        <fieldset @disabled(! $fieldsOpen)>
            @include('admin.hooks.hookChoices', ['address' => old('address', ''), 'chosen' => array_values(array_filter((array) old('hooks', []), is_string(...))), 'carries' => old('carriesPersonalData') === '1', 'exportNotPermitted' => $exportNotPermitted])
        </fieldset>
    </x-modal-page>
</x-layouts.admin>
