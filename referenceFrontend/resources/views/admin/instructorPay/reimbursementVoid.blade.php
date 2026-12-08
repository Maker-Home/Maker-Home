{{--
    Void an approved reimbursement request (App\Http\Controllers\Admin\InstructorPay\ShowReimbursementAnswer,
    INS-11): the request (admin.instructorPay.reimbursementFacts), what a void does, and the reason, which the
    instructor is told. It is a form's own page (<x-modal-page>), carrying $idempotencyKey and the request's version
    tag as it was drawn.
--}}
@use('App\Support\Admin\IdempotencyKeys')
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page operation="voidReimbursementRequest" :title="$title" id="voidReimbursement" testid="voidReimbursementForm" save="Void" :back="$back"
                  :action="route('admin.instructorPay.reimbursements.void', ['reimbursementRequestId' => $asked->id])" :refusal="$faults->refusalFor($form)" :etag="\App\Support\Admin\RecordTags::forForm(request(), $form, $asked->etag)">
        <x-slot:line>A second line takes the amount off, so nothing is owed for it. Nothing is changed or removed.</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @include('admin.instructorPay.reimbursementFacts')
        <x-field :form="$form" :faults="$faults" field="reason" label="Reason" type="textarea" value="" required hint="The instructor is told." testid="reason" />
    </x-modal-page>
</x-layouts.admin>
