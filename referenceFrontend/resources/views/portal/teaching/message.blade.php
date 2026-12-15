{{--
    Message the class (App\Http\Controllers\Portal\Teaching\ShowSessionMessage, EVT-11, POR-12), a page of
    its own made for a phone (<x-modal-page>): the line of who it goes to and how, Subject, Message,
    and Send. A refusal is drawn above the form in the server's words, and at each field it names, with
    what was typed kept. $idempotencyKey is the key the form sends, so a second press sends once.
--}}
@use('App\Http\Controllers\Portal\Teaching\ShowSessionMessage')
@use('App\Support\Admin\IdempotencyKeys')
<x-layouts.portal :title="$title" width="reading">
    <x-modal-page :title="$title" id="sessionMessage" testid="classMessageForm" save="Send"
                  :back="$back" :action="$action" :refusal="$faults->refusalFor($form)">
        <x-slot:line>To everyone registered for {{ $session->title }}, sent to them on the channels they chose. A parent or guardian of anyone under 18 gets it too.</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <x-field :form="$form" :faults="$faults" field="subject" label="Subject" width="long" required :maxlength="ShowSessionMessage::SUBJECT_LENGTH" testid="messageSubject" />
        <x-field :form="$form" :faults="$faults" field="body" label="Message" type="textarea" required rows="8" :maxlength="ShowSessionMessage::BODY_LENGTH" />
    </x-modal-page>
</x-layouts.portal>
