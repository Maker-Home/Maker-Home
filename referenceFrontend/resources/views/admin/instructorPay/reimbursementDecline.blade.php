{{--
    Decline a reimbursement request (App\Http\Controllers\Admin\InstructorPay\ShowReimbursementAnswer, INS-10): the
    request (admin.instructorPay.reimbursementFacts), then the reason, which the instructor is told. It is a form's
    own page (<x-modal-page>), carrying $idempotencyKey and the request's version tag as it was drawn.
--}}
@use('App\Support\Admin\IdempotencyKeys')
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page operation="declineReimbursementRequest" :title="$title" id="declineReimbursement" testid="declineReimbursementForm" save="Decline" :back="$back"
                  :action="route('admin.instructorPay.reimbursements.decline', ['reimbursementRequestId' => $asked->id])" :refusal="$faults->refusalFor($form)" :etag="\App\Support\Admin\RecordTags::forForm(request(), $form, $asked->etag)">
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @include('admin.instructorPay.reimbursementFacts')
        <x-field :form="$form" :faults="$faults" field="reason" label="Reason" type="textarea" value="" required hint="The instructor is told." testid="reason" />
    </x-modal-page>
</x-layouts.admin>
