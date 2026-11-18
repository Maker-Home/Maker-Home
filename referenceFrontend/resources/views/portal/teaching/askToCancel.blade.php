{{--
    Ask to cancel (App\Http\Controllers\Portal\Teaching\ShowAskToCancel, EVT-11, POR-12), a page of its own
    made for a phone (<x-modal-page>): Reason, and Send request. A refusal is drawn at the top in the
    server's words, with what was typed kept. $idempotencyKey is the key the form sends, so a second press
    asks once.
--}}
@use('App\ApiClient\EventChangeRequestType')
@use('App\Http\Controllers\Portal\Teaching\ShowAskToCancel')
@use('App\Support\Admin\IdempotencyKeys')
<x-layouts.portal :title="ShowAskToCancel::TITLE" width="reading">
    <x-modal-page :title="ShowAskToCancel::TITLE" id="askToCancel" testid="askToCancelForm" save="Send request"
                  :back="$back" :action="$action" :refusal="$faults->refusalFor($form)">
        <x-slot:line>{{ $event->title }}</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <input type="hidden" name="type" value="{{ EventChangeRequestType::Cancel->value }}">
        @include('admin.shared.field', ['form' => $form, 'field' => 'reason', 'name' => 'reason', 'label' => 'Reason', 'type' => 'textarea', 'required' => true])
    </x-modal-page>
</x-layouts.portal>
