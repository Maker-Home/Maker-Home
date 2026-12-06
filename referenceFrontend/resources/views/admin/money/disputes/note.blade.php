{{--
    The form that adds a note to a dispute (App\Http\Controllers\Admin\Money\Disputes\ShowAddDisputeNote,
    PAY-11, W-16 step 2): $dispute as read, $key the form's idempotency key, $mayAdd whether the person may
    add one, its Save drawn disabled with the kit's words where not, and $kept the place the dispute's page
    was opened from, which its way back keeps. It asks the note's words: what was sent to the payment company,
    or what the payer said. It is a form's own page (<x-modal-page>), opened from Add note on the dispute's
    Notes card; its save redraws the notes and the head (ShowDispute::NOTES).
--}}
@use('App\Http\Controllers\Admin\Money\Disputes\ShowDispute')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = ShowDispute::NOTE_FORM;
    $title = 'Add a note to the dispute by '.$dispute->payer->name;
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page operation="addDisputeNote" :title="$title" id="addDisputeNote" testid="noteForm" save="Add the note"
                  :back="route('admin.disputes.show', ['disputeId' => $dispute->id, ...$kept])"
                  :action="route('admin.disputes.notes', ['disputeId' => $dispute->id])" :refusal="$faults->refusalFor($form)" :saveDisabled="$mayAdd ? null : \App\Support\Kit\NoPermission::WORDS">
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $key }}">
        <x-field :form="$form" :faults="$faults" field="words" label="Note" type="textarea" value="" required hint="What you sent the payment company, or what the payer said." />
    </x-modal-page>
</x-layouts.admin>
