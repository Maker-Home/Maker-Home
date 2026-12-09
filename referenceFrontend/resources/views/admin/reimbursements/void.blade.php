{{--
    Void an approved reimbursement request (App\Http\Controllers\Admin\Reimbursements\ShowReimbursementAnswer,
    PAY-77): the request (admin.reimbursements.facts), what a void does for its way, and the reason, which the
    person is told. It is a form's own page (<x-modal-page>), carrying $idempotencyKey, the request's version tag as
    it was drawn and where it was opened from.
--}}
@use('App\ApiClient\ReimbursementMethod')
@use('App\Http\Controllers\Admin\Reimbursements\ReimbursementsTabs')
@use('App\Support\Admin\IdempotencyKeys')
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page operation="voidReimbursementRequest" :title="$title" id="voidReimbursement" testid="voidReimbursementForm" save="Void" :back="$back"
                  :action="route('admin.reimbursements.void', ['reimbursementRequestId' => $asked->id, ...$from])" :refusal="$faults->refusalFor($form)" :etag="\App\Support\Admin\RecordTags::forForm(request(), $form, $asked->etag)">
        <x-slot:line>{{ $asked->method === ReimbursementMethod::Credit ? 'The credit is taken back whole, so they can spend it no more. Nothing is changed or removed.' : 'A second line takes the amount off, so nothing is owed for it. Nothing is changed or removed.' }}</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @if ($fromInstructorPay)
            <input type="hidden" name="{{ ReimbursementsTabs::FROM }}" value="{{ ReimbursementsTabs::FROM_INSTRUCTOR_PAY }}">
        @endif
        @include('admin.reimbursements.facts')
        <x-field :form="$form" :faults="$faults" field="reason" label="Reason" type="textarea" value="" required hint="The person is told." testid="reason" />
    </x-modal-page>
</x-layouts.admin>
