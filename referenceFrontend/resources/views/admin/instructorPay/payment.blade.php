{{--
    A payment to an instructor (App\Http\Controllers\Admin\InstructorPay\ShowInstructorPayment, INS-6):
    $payment as read: whom it was paid to, the day, how, its reference and its amount, the server's; the
    lines it covers, each with its class, what it was worked from and its amount; its note; who recorded
    it; where it was voided, who voided it and why; and, where it has a posting to the books the person may
    read ($posting), its posting line (<x-feature::accounting.posting-line>), whose Retry is a step of the modal. The page asking opens it in a modal, by the
    element marked data-mh-modal-body; with script off it is a page of its own, with a way back.
--}}
@use('App\Http\Controllers\Admin\InstructorPay\EarningWords')
@use('App\Http\Controllers\Admin\InstructorPay\InstructorPaymentWords')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
@php
    $title = 'Payment to '.$payment->instructor->name;
    $recordedBy = InstructorPaymentWords::recordedBy($payment);
@endphp
<x-layouts.admin :title="$title" width="reading">
    <section class="mh-modal-page" data-mh-modal-body data-mh-modal-title="{{ $title }}" data-mh-modal-title-id="instructorPaymentTitle" aria-labelledby="instructorPaymentTitle" data-testid="instructorPayment">
        <x-modal-header :title="$title" id="instructorPaymentTitle">
            @if ($payment->void !== null)
                <p class="mh-modal__line" data-testid="paymentVoided">{{ InstructorPaymentWords::voided($payment->void) }}</p>
            @endif
        </x-modal-header>
        <div class="mh-modal__answer">
            <dl class="row mb-3">
                <dt class="col-5">Date paid</dt>
                <dd class="col-7">{{ MembershipWords::day($payment->paidOn) }}</dd>
                <dt class="col-5">Method</dt>
                <dd class="col-7">{{ MoneyWords::outsideMethod($payment->method) }}</dd>
                <dt class="col-5">Reference</dt>
                <dd class="col-7">{{ $payment->reference ?? '—' }}</dd>
                <dt class="col-5">Amount</dt>
                <dd class="col-7" data-testid="paymentAmount">{{ InstructorPaymentWords::amount($payment) }}</dd>
                <dt class="col-5">Note</dt>
                <dd class="col-7" data-testid="paymentNote">{{ $payment->note ?? '—' }}</dd>
                @if ($recordedBy !== null)
                    <dt class="col-5">Recorded by</dt>
                    <dd class="col-7" data-testid="recordedBy">{{ $recordedBy }}</dd>
                @endif
            </dl>
            <div id="instructorPaymentPosting" data-mh-part><x-feature::accounting.posting-line :posting="$posting" target="instructorPaymentPosting" :books="$booksName" step /></div>
            <x-table label="The lines it covers" :headings="['Class', 'Worked from', 'Amount']">
                @foreach ($payment->earnings as $line)
                    <tr data-testid="paymentLine">
                        <td>{{ \App\Http\Controllers\Admin\InstructorPay\EarningWords::about($line) }}</td>
                        <td>{{ EarningWords::workedFrom($line) }}</td>
                        <td>{{ EarningWords::amount($line) }}</td>
                    </tr>
                @endforeach
            </x-table>
        </div>
        <footer class="mh-modal__actions">
            <x-button :href="route('admin.instructorPay.paid')" data-mh-modal-close>Close</x-button>
        </footer>
    </section>
</x-layouts.admin>
