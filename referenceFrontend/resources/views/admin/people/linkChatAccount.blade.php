{{--
    Link chat account (App\Http\Controllers\Admin\People\ShowLinkChatAccount, SLK-2): the chat service, of
    $transports, those that take a link now, each named with the account it replaces where $linked holds
    one, and the account's id on it. It is a form's own page (<x-modal-page>): the Channels card opens it in
    a modal, and it is a page of its own with script off. A refusal comes back here with the server's words
    and what was typed. Where the chat services could not be read ($transportsRefusal), or none takes a
    link, the page says so and draws no form. The form carries $etag, the version tag of the person it was
    drawn with (App\Support\Admin\RecordTags).
--}}
@use('App\Http\Controllers\Admin\People\ShowLinkChatAccount')
@php
    $form = ShowLinkChatAccount::FORM;
    $chosen = $faults->form === $form ? old('pluginId') : null;
    $fault = $faults->fieldFor($form, 'pluginId');
@endphp
<x-layouts.admin :title="ShowLinkChatAccount::TITLE" width="reading">
    @if ($transportsRefusal !== null || $transports === [])
        <x-page-header :title="ShowLinkChatAccount::TITLE" :back="route('admin.people.messages', ['personId' => $person->id])" back-label="Messages" />
        @if ($transportsRefusal !== null)
            <x-refusal :refusal="$transportsRefusal" />
        @else
            <p data-testid="noChatTransport">No chat service can link accounts right now.</p>
        @endif
    @else
        <x-modal-page :title="ShowLinkChatAccount::TITLE" id="chatAccount" testid="linkChatAccountForm" save="Link"
                      :back="route('admin.people.messages', ['personId' => $person->id])"
                      :action="route('admin.people.chatAccounts.tie', ['personId' => $person->id])"
                      :refusal="$faults->refusalFor($form)" :etag="$etag">
            <x-slot:line>{{ $person->displayName }}</x-slot:line>
            <div class="mb-3">
                <label class="form-label required" for="chatAccount-pluginId">Chat service</label>
                <select @class(['form-select', 'is-invalid' => $fault !== null]) id="chatAccount-pluginId" name="pluginId" required
                        @if ($fault !== null) aria-invalid="true" aria-describedby="chatAccount-pluginId-error" @endif>
                    @foreach ($transports as $transport)
                        <option value="{{ $transport->pluginId }}" @selected($chosen === $transport->pluginId)>{{ $transport->name }}{{ isset($linked[$transport->pluginId]) ? ', replacing '.$linked[$transport->pluginId] : '' }}</option>
                    @endforeach
                </select>
                @if ($fault !== null)
                    <div class="invalid-feedback" id="chatAccount-pluginId-error">{{ $fault }}</div>
                @endif
            </div>
            @include('admin.shared.field', ['form' => $form, 'field' => 'account', 'name' => 'account', 'label' => 'Account ID', 'required' => true, 'autocomplete' => 'off', 'value' => ''])
        </x-modal-page>
    @endif
</x-layouts.admin>
