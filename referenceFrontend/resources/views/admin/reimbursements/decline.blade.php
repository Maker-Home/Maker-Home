{{--
    Decline a reimbursement request (App\Http\Controllers\Admin\Reimbursements\ShowReimbursementAnswer, PAY-76): the
    request (admin.reimbursements.facts), then the reason, which the person is told. It is a form's own page
    (<x-modal-page>), carrying $idempotencyKey, the request's version tag as it was drawn and where it was opened
    from.
--}}
@use('App\Http\Controllers\Admin\Reimbursements\ReimbursementsTabs')
@use('App\Support\Admin\IdempotencyKeys')
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page operation="declineReimbursementRequest" :title="$title" id="declineReimbursement" testid="declineReimbursementForm" save="Decline" :back="$back"
                  :action="route('admin.reimbursements.decline', ['reimbursementRequestId' => $asked->id, ...$from])" :refusal="$faults->refusalFor($form)" :etag="\App\Support\Admin\RecordTags::forForm(request(), $form, $asked->etag)">
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @if ($fromInstructorPay)
            <input type="hidden" name="{{ ReimbursementsTabs::FROM }}" value="{{ ReimbursementsTabs::FROM_INSTRUCTOR_PAY }}">
        @endif
        @include('admin.reimbursements.facts')
        <x-field :form="$form" :faults="$faults" field="reason" label="Reason" type="textarea" value="" required hint="The person is told." testid="reason" />
    </x-modal-page>
</x-layouts.admin>
