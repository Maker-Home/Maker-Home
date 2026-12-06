{{--
    The form that closes a case of a failed payment (App\Http\Controllers\Admin\Money\Recovery\ShowCloseRecoveryCase,
    PAY-22, R647): $case as read. It names the payer and what the case owes, says that closing stops its
    messages and retries and leaves what it owes owed, and asks why; the payer is not shown the reason. It
    is a form's own page (<x-modal-page>).
--}}
@use('App\Http\Controllers\Admin\Money\Recovery\ShowCloseRecoveryCase')
@use('App\Support\Admin\MoneyWords')
@php
    $form = ShowCloseRecoveryCase::FORM;
    $title = 'Close the case of '.$case->payer->name;
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page operation="closeRecoveryCase" :title="$title" id="closeCase" testid="closeCaseForm" save="Close the case" :back="route('admin.recoveryCases.show', ['recoveryCaseId' => $case->id, ...\App\Support\Admin\Lists\OpenedFrom::kept(request())])"
                  :action="route('admin.recoveryCases.closure', ['recoveryCaseId' => $case->id, ...\App\Support\Admin\Lists\OpenedFrom::kept(request())])" :refusal="$faults->refusalFor($form)"
                  :etag="\App\Support\Admin\RecordTags::forForm(request(), $form, $case->etag)">
        <x-slot:line>No more messages or retries follow. The {{ MoneyWords::money($case->owed) }} it owes stays owed, and no money moves.</x-slot:line>
        @foreach (\App\Support\Admin\Lists\OpenedFrom::kept(request()) as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
        <x-field :form="$form" :faults="$faults" field="reason" label="Reason" type="textarea" value="" required hint="For the admins. The payer is not shown it." />
    </x-modal-page>
</x-layouts.admin>
