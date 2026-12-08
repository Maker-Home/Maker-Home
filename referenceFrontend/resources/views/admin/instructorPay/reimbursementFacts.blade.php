{{--
    A reimbursement request as the treasurer's answers to it show it (admin.instructorPay.reimbursementApprove,
    reimbursementDecline and reimbursementVoid, INS-10, INS-11): the request ($asked) as the server answers it,
    Instructor, Class, Amount (with what was approved where less) and What for, then its receipt, each picture
    small, opening whole in a new tab of the browser.
--}}
@use('App\Support\InstructorPay\ReimbursementWords')
<dl class="row mb-3">
    <dt class="col-5">Instructor</dt>
    <dd class="col-7" data-testid="reimbursementInstructor"><x-person-link :person="$asked->instructor" /></dd>
    <dt class="col-5">Class</dt>
    <dd class="col-7">{{ $asked->event->name }}</dd>
    <dt class="col-5">Amount</dt>
    <dd class="col-7" data-testid="reimbursementAmount">{{ ReimbursementWords::amount($asked) }}</dd>
    <dt class="col-5">What for</dt>
    <dd class="col-7">{{ $asked->description }}</dd>
</dl>
<div class="d-flex flex-wrap gap-2 mb-3" data-testid="reimbursementReceipts">
    @foreach ($asked->receipts as $receipt)
        <x-picture :picture="$receipt" opens size="small" :alt="'Receipt, page '.($loop->index + 1)" lazy testid="reimbursementReceipt" />
    @endforeach
</div>
