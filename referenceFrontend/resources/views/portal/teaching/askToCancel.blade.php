{{--
    Ask to cancel (App\Http\Controllers\Portal\Teaching\ShowAskToCancel, EVT-11, POR-12), a page of its own
    made for a phone (<x-modal-page>): Reason, and Send request. Where the cancel would be made at once
    ($atOnce) the page is Cancel this class ($title) and its button Cancel class ($save), and the form
    carries RequestChange::AT_ONCE. A refusal is drawn at the top in the
    server's words, with what was typed kept. $idempotencyKey is the key the form sends, so a second press
    asks once.
--}}
@use('App\ApiClient\EventChangeRequestType')
@use('App\Http\Controllers\Portal\Teaching\RequestChange')
@use('App\Support\Admin\IdempotencyKeys')
<x-layouts.portal :title="$title" width="reading">
    <x-modal-page :title="$title" id="askToCancel" testid="askToCancelForm" :save="$save"
                  :back="$back" :action="$action" :refusal="$faults->refusalFor($form)">
        <x-slot:line>{{ $event->title }}</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <input type="hidden" name="type" value="{{ EventChangeRequestType::Cancel->value }}">
        @if ($atOnce)
            <input type="hidden" name="{{ RequestChange::AT_ONCE }}" value="1">
        @endif
        @include('admin.shared.field', ['form' => $form, 'field' => 'reason', 'name' => 'reason', 'label' => 'Reason', 'type' => 'textarea', 'required' => true])
    </x-modal-page>
</x-layouts.portal>
