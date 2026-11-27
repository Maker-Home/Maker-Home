{{--
    Appeal (App\Http\Controllers\Portal\NoShows\ShowNoShowAppeal, EVT-22), a form's own page (<x-modal-page>)
    that the home's To finish and the person's registrations open in the modal: the class ($classTitle) and
    the day it ended ($day, where the class could be read), the field Reason, Send appeal and Cancel. The
    form carries $idempotencyKey and $carried, the page it comes back to. A refusal comes back here in the
    server's words: under Reason where it names the reason, with what was typed, and otherwise at the top.
--}}
@use('App\Http\Controllers\Portal\NoShows\NoShowAppealForm')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = NoShowAppealForm::FORM;
    $fault = $faults->fieldFor($form, 'reason');
    $typed = $faults->form === $form ? old('reason', '') : '';
    $typed = is_string($typed) ? $typed : '';
@endphp
<x-layouts.portal :title="$title" width="reading">
    <x-modal-page :title="$title" id="noShowAppeal" testid="noShowAppealForm" save="Send appeal"
                  :back="$back" :action="$action" :refusal="$fault === null ? $faults->refusalFor($form) : null">
        <x-slot:line>{{ $day === null ? $classTitle : $classTitle.', '.$day }}</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @foreach ($carried as $field => $value)
            <input type="hidden" name="{{ $field }}" value="{{ $value }}">
        @endforeach
        <x-field id="noShowAppeal-reason" field="reason" label="Reason" type="textarea" rows="4" :value="$typed" :maxlength="NoShowAppealForm::REASON_MAX" required :error="$fault" testid="noShowAppealReason" />
    </x-modal-page>
</x-layouts.portal>
