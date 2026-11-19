{{--
    Record payment (App\Http\Controllers\Admin\InstructorPay\ShowRecordInstructorPayment, INS-6): a payment
    made to the instructor of $owed outside the system, against the lines ticked on the Approved tab
    ($lines, each with its amount as the server answers it, sent as `earningIds`). The payment's amount is
    the server's to work out, so no total is drawn. It asks how it was paid (Check, Bank transfer, Cash, as
    the invoice's form words them), the reference, the day it was paid ($today to start with) and a note.
    It is a form's own page (<x-modal-page>), carrying $idempotencyKey.

    The server names a refused line by its place in the list that was sent (`earningIds.N`), so each fault
    is matched to its line through that list (old('earningIds')): drawn beside the line where it is still
    owed, and above the lines, in the server's words, where it has left the list. Where no line is drawn
    the page offers no form: it says no line is ticked ($ticked false), or that the lines ticked are no
    longer owed and leads to the Paid tab, with any refusal and faults the last sending left.
--}}
@use('App\ApiClient\LedgerOutsideMethod')
@use('App\Http\Controllers\Admin\InstructorPay\EarningWords')
@use('App\Http\Controllers\Admin\InstructorPay\ShowRecordInstructorPayment')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MoneyWords')
@php
    $form = ShowRecordInstructorPayment::FORM;
    $name = $owed?->instructor->name;
    $title = $name === null ? 'Record payment' : 'Pay '.$name;
    $chosen = $faults->form === $form ? (string) old('method', '') : '';
    $linesFault = $faults->fieldFor($form, 'earningIds');
    $sent = $faults->form === $form ? old('earningIds', []) : [];
    $lineFaults = [];
    foreach (is_array($sent) ? $sent : [] as $index => $sentId) {
        $words = $faults->fieldFor($form, 'earningIds.'.$index);
        if ($words !== null && is_string($sentId)) {
            $lineFaults[$sentId] = $words;
        }
    }
    $drawn = array_flip(array_map(static fn ($line): string => $line->id, $lines));
    $leftOut = array_values(array_diff_key($lineFaults, $drawn));
@endphp
<x-layouts.admin :title="$title" width="reading">
    @if ($lines === [])
        <section class="mh-modal-page" data-mh-modal-body data-mh-modal-title="{{ $title }}" data-mh-modal-title-id="recordInstructorPaymentTitle" aria-labelledby="recordInstructorPaymentTitle" data-testid="nothingToRecord">
            <header class="mh-modal__header">
                <h1 class="mh-modal__title" id="recordInstructorPaymentTitle">{{ $title }}</h1>
            </header>
            @if ($faults->refusalFor($form) !== null)
                <div class="mh-modal__refusal" data-mh-modal-refusal tabindex="-1"><x-refusal :refusal="$faults->refusalFor($form)" /></div>
            @endif
            <div class="mh-modal__answer">
                @foreach ($leftOut as $words)
                    <p class="text-danger" data-testid="lineLeftOut">A line ticked is left out: {{ $words }}</p>
                @endforeach
                @if ($ticked)
                    <p class="mb-0" data-testid="noLongerOwed">The lines ticked are no longer owed. They may have been paid already: <a href="{{ route('admin.instructorPay.paid', ['personId' => $personId]) }}" data-testid="seePaid">see the Paid tab</a>.</p>
                @else
                    <p class="mb-0" data-testid="noLinesTicked">No line is ticked. Close this, tick the lines to pay, and press Record payment again.</p>
                @endif
            </div>
            <footer class="mh-modal__actions">
                <a class="btn btn-outline-secondary" href="{{ route('admin.instructorPay.approved') }}" data-mh-modal-close>Close</a>
            </footer>
        </section>
    @else
        <x-modal-page :title="$title" id="recordInstructorPayment" testid="recordInstructorPaymentForm" save="Record" :back="route('admin.instructorPay.approved')"
                      :action="route('admin.instructorPay.record', ['personId' => $personId])" :refusal="$faults->refusalFor($form)">
            <x-slot:line>Money paid to {{ $name }} outside this system. The payment is the total of the lines ticked.</x-slot:line>
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
            <h2 class="h4">Lines ticked</h2>
            @foreach ($leftOut as $words)
                <p class="text-danger" data-testid="lineLeftOut">A line ticked is left out: {{ $words }}</p>
            @endforeach
            <ul class="list-unstyled mb-3" data-testid="paidLines">
                @foreach ($lines as $line)
                    <li data-testid="paidLine">
                        <input type="hidden" name="earningIds[]" value="{{ $line->id }}">
                        {{ $line->event->title }}: {{ EarningWords::amount($line) }}
                        @if (isset($lineFaults[$line->id]))
                            <div class="invalid-feedback d-block">{{ $lineFaults[$line->id] }}</div>
                        @endif
                    </li>
                @endforeach
            </ul>
            @if ($linesFault !== null)
                <div class="invalid-feedback d-block mb-3">{{ $linesFault }}</div>
            @endif
            <fieldset class="mb-3">
                <legend class="form-label required">Method</legend>
                @foreach ([LedgerOutsideMethod::Check, LedgerOutsideMethod::Transfer, LedgerOutsideMethod::Cash] as $method)
                    <label class="form-check">
                        <input class="form-check-input" type="radio" name="method" value="{{ $method->value }}" @checked($chosen === $method->value) data-testid="method-{{ $method->value }}">
                        <span class="form-check-label">{{ MoneyWords::outsideMethod($method) }}</span>
                    </label>
                @endforeach
                @if ($faults->fieldFor($form, 'method') !== null)
                    <div class="invalid-feedback d-block">{{ $faults->fieldFor($form, 'method') }}</div>
                @endif
            </fieldset>
            @include('admin.shared.field', ['form' => $form, 'field' => 'reference', 'name' => 'reference', 'label' => 'Reference', 'autocomplete' => 'off', 'value' => '', 'testid' => 'reference', 'hint' => 'Check number or transfer reference'])
            @include('admin.shared.field', ['form' => $form, 'field' => 'paidOn', 'name' => 'paidOn', 'label' => 'Date paid', 'type' => 'date', 'required' => true, 'value' => $today, 'testid' => 'paidOn'])
            @include('admin.shared.field', ['form' => $form, 'field' => 'note', 'name' => 'note', 'label' => 'Note', 'type' => 'textarea', 'value' => '', 'testid' => 'note'])
        </x-modal-page>
    @endif
</x-layouts.admin>
