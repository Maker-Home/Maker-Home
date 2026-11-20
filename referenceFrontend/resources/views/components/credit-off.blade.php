{{--
    The credit that comes off a total and what is paid for the rest (docs/design.md PAY-32), drawn below the
    total where the server says some comes off: "Credit" with the amount taken off, and "You pay" with what the
    card is charged. Nothing is drawn where no credit comes off. The page works nothing out: both amounts are
    the server's, `creditApplied` and `amountDue`.
--}}
@props(['credit', 'due', 'testid' => 'credit'])
@use('App\Support\Admin\MembershipWords')
@if ($credit->amount > 0)
    <p class="d-flex justify-content-between mb-1" data-testid="{{ $testid }}Credit"><span>Credit</span><span>−{{ MembershipWords::money($credit) }}</span></p>
    <p {{ $attributes->class(['fw-bold d-flex justify-content-between']) }} data-testid="{{ $testid }}Due"><span>You pay</span><span>{{ MembershipWords::money($due) }}</span></p>
@endif
