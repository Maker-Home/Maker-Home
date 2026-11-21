{{--
    The banner of a payment problem at the top of every portal page (App\Providers\PortalPaymentProblemServiceProvider,
    PAY-23, POR-6): the kit's alert in the danger colour, full width, where the layout draws banners. For each
    payment of the person's that failed and is still due, as the server lists their open cases
    (App\Services\Portal\PaymentProblems, one call a page), the sentence of the notice that it is still due,
    with what it owes and what it is for, the day the membership's grace ends where the case gives one, and
    Pay now, which leads to To pay on the Billing page, where an invoice is paid with the saved card or
    another. Where the server has more, the last line says so. It draws nothing where nobody is signed in,
    nothing is open or the read fails.
--}}
@inject('paymentProblems', 'App\Services\Portal\PaymentProblems')
@php
    $paymentProblemCases = $paymentProblems->open();
@endphp
@if ($paymentProblemCases !== null)
    <div class="alert alert-danger" role="status" data-testid="paymentProblem">
        <ul class="list-unstyled mb-0 d-flex flex-column gap-2">
            @foreach ($paymentProblemCases->items as $paymentProblemCase)
                <li class="d-flex flex-wrap align-items-center justify-content-between gap-2" data-testid="paymentProblemCase">
                    <p class="mb-0">
                        Your payment of {{ \App\Support\Admin\MembershipWords::money($paymentProblemCase->owed) }} for {{ $paymentProblemCase->words }} is still due.
                        @if ($paymentProblemCase->graceEndsOn !== null)
                            <span data-testid="paymentProblemGrace">Your membership stays active through {{ \App\Support\Admin\MembershipWords::day($paymentProblemCase->graceEndsOn) }}.</span>
                        @endif
                    </p>
                    <a class="btn btn-sm btn-danger" href="{{ route('portal.payments') }}#toPay" data-testid="paymentProblemPay">Pay now<span class="visually-hidden">, {{ $paymentProblemCase->words }}</span></a>
                </li>
            @endforeach
            @if ($paymentProblemCases->nextCursor !== null)
                <li data-testid="paymentProblemMore">You have more payments due.</li>
            @endif
        </ul>
    </div>
@endif
