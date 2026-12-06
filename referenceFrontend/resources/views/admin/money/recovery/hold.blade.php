{{--
    The form that holds a case of a failed payment (App\Http\Controllers\Admin\Money\Recovery\ShowHoldRecoveryCase,
    PAY-26): $case as read. It asks why, and for a promise to
    pay the day the payment is expected, and says what a hold does. It is a form's own page
    (<x-modal-page>), sent as PUT.
--}}
@use('App\Http\Controllers\Admin\Money\Recovery\ShowHoldRecoveryCase')
@php
    $form = ShowHoldRecoveryCase::FORM;
    $title = 'Hold the case of '.$case->payer->name;
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page operation="holdRecoveryCase" :title="$title" id="holdCase" testid="holdCaseForm" save="Hold the case" method="put" :back="route('admin.recoveryCases.show', ['recoveryCaseId' => $case->id, ...\App\Support\Admin\Lists\OpenedFrom::kept(request())])"
                  :action="route('admin.recoveryCases.putHold', ['recoveryCaseId' => $case->id, ...\App\Support\Admin\Lists\OpenedFrom::kept(request())])" :refusal="$faults->refusalFor($form)"
                  :etag="\App\Support\Admin\RecordTags::forForm(request(), $form, $case->etag)">
        <x-slot:line>While it is on hold no message is sent and no retry is made. A hold with a day ends after that day, and the messages start again from the first.</x-slot:line>
        @foreach (\App\Support\Admin\Lists\OpenedFrom::kept(request()) as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
        <x-field :form="$form" :faults="$faults" field="reason" label="Reason" type="textarea" value="" required hint="A hardship, or what the payer promised. For the admins; the payer is not shown it." />
        <x-field :form="$form" :faults="$faults" field="expectedPaymentOn" label="Expected payment date" type="date" width="short" value="" hint="For a promise to pay. Leave it empty for a hardship." />
    </x-modal-page>
</x-layouts.admin>
