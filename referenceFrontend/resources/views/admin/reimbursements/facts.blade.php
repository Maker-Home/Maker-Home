{{--
    A reimbursement request as the treasurer's answers to it show it (admin.reimbursements.approve, decline and
    void, PAY-76, PAY-77): the request ($asked) as the server answers it, Person, Class where it names one, Amount
    (with what was approved where it differs), What for and Way, then its receipt, each picture small, opening
    whole in a new tab of the browser.
--}}
@use('App\Support\InstructorPay\ReimbursementWords')
<dl class="row mb-3">
    <dt class="col-5">Person</dt>
    <dd class="col-7" data-testid="reimbursementPerson"><x-person-link :person="$asked->person" /></dd>
    @if ($asked->session !== null)
        <dt class="col-5">Class</dt>
        <dd class="col-7" data-testid="reimbursementClass">{{ $asked->session->name }}</dd>
    @endif
    <dt class="col-5">Amount</dt>
    <dd class="col-7" data-testid="reimbursementAmount">{{ ReimbursementWords::amount($asked) }}</dd>
    <dt class="col-5">What for</dt>
    <dd class="col-7">{{ $asked->description }}</dd>
    <dt class="col-5">Way</dt>
    <dd class="col-7" data-testid="reimbursementMethod">{{ ReimbursementWords::method($asked) }}</dd>
</dl>
<div class="d-flex flex-wrap gap-2 mb-3" data-testid="reimbursementReceipts">
    @foreach ($asked->receipts as $receipt)
        <x-picture :picture="$receipt" opens size="small" :alt="'Receipt, page '.($loop->index + 1)" lazy testid="reimbursementReceipt" />
    @endforeach
</div>
