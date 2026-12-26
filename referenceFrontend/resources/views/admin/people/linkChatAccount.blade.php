{{--
    Link chat account (App\Http\Controllers\Admin\People\ShowLinkChatAccount, SLK-2): the chat service, of
    $transports, those that take a link now, each named with the account it replaces where $linked holds
    one, and the account's id on it. It is a form's own page (<x-modal-page>): the Channels card opens it in
    a modal, and it is a page of its own with script off. A refusal comes back here with the server's words
    and what was typed. It carries the person's version tag it was drawn with. Where the chat services could not be read ($transportsRefusal), or none takes a
    link, the page says so and draws no form.
--}}
@use('App\Http\Controllers\Admin\People\ShowLinkChatAccount')
@php
    $form = ShowLinkChatAccount::FORM;
    $chosen = $faults->form === $form ? old('pluginId') : null;
    $fault = $faults->fieldFor($form, 'pluginId');
@endphp
<x-layouts.admin :title="ShowLinkChatAccount::TITLE" width="reading">
    @if ($transportsRefusal !== null || $transports === [])
        <x-page-header :title="ShowLinkChatAccount::TITLE" :back="route('admin.people.show', ['personId' => $person->id, ...\App\Support\Admin\Lists\OpenedFrom::keptOrSent(request())]).'#'.\App\Support\Admin\PersonSections::MESSAGES" back-label="Messages" />
        @if ($transportsRefusal !== null)
            <x-refusal :refusal="$transportsRefusal" />
        @else
            <p data-testid="noChatTransport">No chat service can link accounts right now.</p>
        @endif
    @else
        <x-modal-page operation="setPersonChatAccount" :title="ShowLinkChatAccount::TITLE" id="chatAccount" testid="linkChatAccountForm" save="Link"
                      :back="route('admin.people.show', ['personId' => $person->id, ...\App\Support\Admin\Lists\OpenedFrom::keptOrSent(request())]).'#'.\App\Support\Admin\PersonSections::MESSAGES"
                      :action="route('admin.people.chatAccounts.tie', ['personId' => $person->id, ...\App\Support\Admin\Lists\OpenedFrom::keptOrSent(request())])"
                      :refusal="$faults->refusalFor($form)" :etag="\App\Support\Admin\RecordTags::forForm(request(), $form, $person->etag)">
            <x-slot:line>{{ $person->displayName }}</x-slot:line>
            @foreach (\App\Support\Admin\Lists\OpenedFrom::keptOrSent(request()) as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
            <x-field id="chatAccount-pluginId" field="pluginId" label="Chat service" type="select" required :error="$fault">
                @foreach ($transports as $transport)
                    <option value="{{ $transport->pluginId }}" @selected($chosen === $transport->pluginId)>{{ $transport->name }}{{ isset($linked[$transport->pluginId]) ? ', replacing '.$linked[$transport->pluginId] : '' }}</option>
                @endforeach
            </x-field>
            <x-field :form="$form" :faults="$faults" field="account" label="Account ID" width="medium" value="" required autocomplete="off" />
        </x-modal-page>
    @endif
</x-layouts.admin>
