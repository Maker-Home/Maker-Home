{{--
    Void (App\Http\Controllers\Admin\InstructorPay\ShowVoidInstructorPayment, INS-6): a payment to an
    instructor recorded by mistake. It shows $payment's instructor, amount and lines as the server answers
    them, says what a void does, and asks the reason, which is needed. It is a form's own page
    (<x-modal-page>), carrying $idempotencyKey and the filter and the page of the Paid tab it was opened
    from ($kept), so Void goes back to them. A payment voided already, opened by its address, is drawn as
    voided, with who voided it and why, and with no form, and so is one whose Void the server refused as voided
    already, with its refusal.
--}}
@use('App\Http\Controllers\Admin\InstructorPay\EarningWords')
@use('App\Http\Controllers\Admin\InstructorPay\InstructorPaymentWords')
@use('App\Http\Controllers\Admin\InstructorPay\ShowVoidInstructorPayment')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = ShowVoidInstructorPayment::FORM;
    $title = 'Void the payment to '.$payment->instructor->name;
@endphp
<x-layouts.admin :title="$title" width="reading">
    @if ($payment->void !== null)
        <section class="mh-modal-page" data-mh-modal-body data-mh-modal-title="{{ $title }}" data-mh-modal-title-id="voidInstructorPaymentTitle" aria-labelledby="voidInstructorPaymentTitle" data-testid="paymentVoidedAlready">
            <header class="mh-modal__header">
                <h1 class="mh-modal__title" id="voidInstructorPaymentTitle">{{ $title }}</h1>
            </header>
            @if ($faults->refusalFor($form) !== null)
                <div class="mh-modal__refusal" data-mh-modal-refusal tabindex="-1"><x-refusal :refusal="$faults->refusalFor($form)" /></div>
            @endif
            <div class="mh-modal__answer">
                <p>This payment is voided already.</p>
                <p class="mb-0" data-testid="paymentVoided">{{ InstructorPaymentWords::voided($payment->void) }}</p>
            </div>
            <footer class="mh-modal__actions">
                <a class="btn btn-outline-secondary" href="{{ route('admin.instructorPay.paid', $kept) }}" data-mh-modal-close>Close</a>
            </footer>
        </section>
    @else
        <x-modal-page :title="$title" id="voidInstructorPayment" testid="voidInstructorPaymentForm" save="Void" :back="route('admin.instructorPay.paid', $kept)"
                      :action="route('admin.instructorPay.payments.void', ['instructorPaymentId' => $payment->id])" :refusal="$faults->refusalFor($form)">
            <x-slot:line>The payment is kept, marked void, and its lines are owed again.</x-slot:line>
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
            @foreach ($kept as $field => $value)
                <input type="hidden" name="{{ $field }}" value="{{ $value }}">
            @endforeach
            <dl class="row mb-3">
                <dt class="col-5">Instructor</dt>
                <dd class="col-7" data-testid="voidInstructor">{{ $payment->instructor->name }}</dd>
                <dt class="col-5">Amount</dt>
                <dd class="col-7" data-testid="voidAmount">{{ InstructorPaymentWords::amount($payment) }}</dd>
            </dl>
            <ul class="list-unstyled mb-3" data-testid="voidLines">
                @foreach ($payment->earnings as $line)
                    <li data-testid="voidLine">{{ $line->event->title }}: {{ EarningWords::amount($line) }}</li>
                @endforeach
            </ul>
            @include('admin.shared.field', ['form' => $form, 'field' => 'reason', 'name' => 'reason', 'label' => 'Reason', 'type' => 'textarea', 'required' => true, 'value' => '', 'testid' => 'reason'])
        </x-modal-page>
    @endif
</x-layouts.admin>
