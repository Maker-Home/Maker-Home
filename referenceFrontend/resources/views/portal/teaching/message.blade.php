{{--
    Message the class (App\Http\Controllers\Portal\Teaching\ShowClassMessage, EVT-11, POR-12), a page of
    its own made for a phone (<x-modal-page>): the line of who it goes to and by what, Subject, Message,
    and Send. A refusal is drawn above the form in the server's words, and at each field it names, with
    what was typed kept. $idempotencyKey is the key the form sends, so a second press sends once.
--}}
@use('App\Http\Controllers\Portal\Teaching\ShowClassMessage')
@use('App\Support\Admin\IdempotencyKeys')
<x-layouts.portal :title="$title" width="reading">
    <x-modal-page :title="$title" id="classMessage" testid="classMessageForm" save="Send"
                  :back="$back" :action="$action" :refusal="$faults->refusalFor($form)">
        <x-slot:line>To everyone registered for {{ $event->title }}, by email. A parent or guardian of anyone under 18 gets it too.</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @include('admin.shared.field', ['form' => $form, 'field' => 'subject', 'name' => 'subject', 'label' => 'Subject', 'required' => true, 'maxlength' => ShowClassMessage::SUBJECT_LENGTH, 'testid' => 'messageSubject'])
        @include('admin.shared.field', ['form' => $form, 'field' => 'body', 'name' => 'body', 'label' => 'Message', 'type' => 'textarea', 'required' => true, 'rows' => 8, 'maxlength' => ShowClassMessage::BODY_LENGTH])
    </x-modal-page>
</x-layouts.portal>
