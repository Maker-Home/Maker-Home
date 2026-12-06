{{--
    The form that adds a note to a case of a failed payment
    (App\Http\Controllers\Admin\Money\Recovery\ShowAddRecoveryCaseNote, PAY-26, PAY-35): $case as read, $key
    the form's idempotency key, $mayAdd whether the person may add one, its Save drawn disabled with the kit's
    words where not, and $kept the place the case's page was opened from, which its way back keeps. It asks
    the note, for the admins and not shown to the payer, and whether the admin contacted the payer, which
    records the note as a contact. It is a form's own page (<x-modal-page>), opened from Add note on the
    case's Notes card; its save redraws the notes first (ShowRecoveryCase::NOTES).
--}}
@use('App\Http\Controllers\Admin\Money\Recovery\ShowRecoveryCase')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = ShowRecoveryCase::NOTE_FORM;
    $title = 'Add a note to the case of '.$case->payer->name;
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page operation="addRecoveryCaseNote" :title="$title" id="addCaseNote" testid="noteForm" save="Add note"
                  :back="route('admin.recoveryCases.show', ['recoveryCaseId' => $case->id, ...$kept])"
                  :action="route('admin.recoveryCases.notes', ['recoveryCaseId' => $case->id, ...$kept])" :refusal="$faults->refusalFor($form)" :saveDisabled="$mayAdd ? null : \App\Support\Kit\NoPermission::WORDS">
        @foreach ($kept as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $key }}">
        <input type="hidden" name="form" value="{{ $form }}">
        <x-field :form="$form" :faults="$faults" field="words" label="Note" type="textarea" value="" required hint="For the admins. The payer is not shown it." />
        <x-field field="contact" :id="$form.'-contact'" label="I contacted the payer" type="checkbox" value="1" :checked="$faults->form === $form && old('contact') === '1'" />
    </x-modal-page>
</x-layouts.admin>
