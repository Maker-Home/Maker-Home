{{--
    The form that logs a personal contact with a case's payer (App\Http\Controllers\Admin\Money\Recovery\ShowLogContact,
    PAY-26, PAY-35): $case as read, $key the form's idempotency key, and $toBoard whether the form opened
    from the payments board, whose Open view, $board, it then goes back to. It asks what was said, kept as a note that records a
    contact, and says the case then leaves the list of payments to recover. It is a form's own page
    (<x-modal-page>).
--}}
@use('App\Http\Controllers\Admin\Money\Recovery\CaseForms')
@use('App\Http\Controllers\Admin\Money\Recovery\ShowLogContact')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MoneyWords')
@php
    $form = ShowLogContact::FORM;
    $title = 'Log a contact with '.$case->payer->name;
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page operation="addRecoveryCaseNote" :title="$title" id="logContact" testid="logContactForm" save="Log the contact"
                  :back="$toBoard ? $board : route('admin.recoveryCases.show', ['recoveryCaseId' => $case->id, ...\App\Support\Admin\Lists\OpenedFrom::kept(request())])"
                  :action="route('admin.recoveryCases.notes', ['recoveryCaseId' => $case->id, ...\App\Support\Admin\Lists\OpenedFrom::kept(request())])" :refusal="$faults->refusalFor($form)">
        <x-slot:line>{{ $case->words }}, {{ MoneyWords::money($case->owed) }} owed. Once a contact is logged the case leaves the list of payments to recover.</x-slot:line>
        @foreach (\App\Support\Admin\Lists\OpenedFrom::kept(request()) as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $key }}">
        <input type="hidden" name="form" value="{{ $form }}">
        @if ($toBoard)
            <input type="hidden" name="{{ CaseForms::RETURN }}" value="{{ CaseForms::BOARD }}">
        @endif
        <x-field :form="$form" :faults="$faults" field="words" label="Note" type="textarea" value="" required hint="What was said, or how the payer was reached. For the admins; the payer is not shown it." />
    </x-modal-page>
</x-layouts.admin>
