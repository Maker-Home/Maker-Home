{{--
    Message (App\Http\Controllers\Admin\People\ShowSendAdminMessage, ADM-2): what to say to $person, as plain
    text of up to 4,000 characters, sent on the channels they chose, which the line under the title says, and whom it is sent as (<x-choices>): the
    signed-in admin's own name ($writerName; "Your name" where the read gave none), or the organization's general
    sender in its words ($senderWords), under the heading "Send as"; $sentAs is the choice ticked, the organization's setting unless the form came back. It is a form's own page (<x-modal-page>):
    the Messages card opens it in a modal, and it is a page of its own with script off. A refusal comes back
    here with the server's words and what was typed. $idempotencyKey is the key the form sends, so a second
    press sends once. Its way back and its sending keep the address the person's page was opened from.
--}}
@use('App\Http\Controllers\Admin\People\ShowSendAdminMessage')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\Lists\OpenedFrom')
@php
    $form = ShowSendAdminMessage::FORM;
    $kept = OpenedFrom::keptOrSent(request());
@endphp
<x-layouts.admin :title="ShowSendAdminMessage::TITLE" width="reading">
    <x-modal-page operation="sendAdminMessage" :title="ShowSendAdminMessage::TITLE" id="adminMessage" testid="adminMessageForm" save="Send"
                  :back="route('admin.people.show', ['personId' => $person->id, ...$kept]).'#'.\App\Support\Admin\PersonSections::MESSAGES"
                  :action="route('admin.people.adminMessages.send', ['personId' => $person->id, ...$kept])"
                  :refusal="$faults->refusalFor($form)">
        <x-slot:line>{{ $person->displayName }}, by the channels they chose</x-slot:line>
        @foreach ($kept as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <x-field :form="$form" :faults="$faults" field="text" label="Message" type="textarea" maxlength="4000" required />
        <x-choices name="sentAs" label="Send as" :choices="['admin' => $writerName !== '' ? $writerName : 'Your name', 'organization' => $senderWords]"
                   :value="$sentAs" :form="$form" field="sentAs" :faults="$faults" stacked :hide-label="false" required testid="sentAs" />
    </x-modal-page>
</x-layouts.admin>
