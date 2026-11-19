{{--
    Change amount (App\Http\Controllers\Admin\InstructorPay\ShowChangeEarningAmount, INS-5): the figure
    the instructor of $line is to have for its class in all, left empty, and the reason. Above them, the
    instructor's lines of the class ($theirs) as the server answers them, each with its type, amount and
    status, and nothing added up; $more says more lines of the class are on record than were read. It is
    a form's own page (<x-modal-page>), carrying $idempotencyKey, the line's currency and the page of the
    tab it was opened from ($cursor). A fault of the amount or of its
    currency (`amount.amount`, `amount.currency`) is drawn beside Amount.
--}}
@use('App\ApiClient\InstructorEarningStatus')
@use('App\Http\Controllers\Admin\InstructorPay\EarningWords')
@use('App\Http\Controllers\Admin\InstructorPay\InstructorPayTabs')
@use('App\Http\Controllers\Admin\InstructorPay\ShowChangeEarningAmount')
@use('App\Http\Controllers\Admin\Money\MoneyForms')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = ShowChangeEarningAmount::FORM;
    $name = $line->instructor->name;
    $title = $name.'\'s pay for '.$line->event->title;
    $amountField = $faults->fieldFor($form, 'amount.currency') !== null ? 'amount.currency' : 'amount.amount';
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page :title="$title" id="changeAmount" testid="changeAmountForm" save="Save" :back="InstructorPayTabs::atPage(route('admin.instructorPay.index'), $cursor)"
                  :action="route('admin.instructorPay.corrections', ['eventId' => $line->event->id, 'instructorEarningId' => $line->id])" :refusal="$faults->refusalFor($form)">
        <x-slot:line>Saving approves every line of {{ $name }}'s for this class that waits.</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <input type="hidden" name="{{ MoneyForms::CURRENCY }}" value="{{ $line->amount->currency }}">
        @if ($cursor !== null)
            <input type="hidden" name="cursor" value="{{ $cursor }}">
        @endif
        <h2 class="h4">{{ $name }}'s lines for this class</h2>
        <ul class="list-unstyled mb-3" data-testid="theirLines">
            @foreach ($theirs as $their)
                <li data-testid="theirLine">{{ EarningWords::type($their, $read) }}: {{ EarningWords::amount($their) }}, {{ match ($their->status) { InstructorEarningStatus::Approved => 'approved', InstructorEarningStatus::Waiting => 'waiting', default => strtolower(\App\Support\Admin\Words::of($their->status)) } }}</li>
            @endforeach
        </ul>
        @if ($more)
            <p class="text-secondary">This class has more lines than are shown here.</p>
        @endif
        @include('admin.shared.field', ['form' => $form, 'field' => 'amount', 'apiField' => $amountField, 'name' => 'amount', 'label' => 'Amount', 'required' => true, 'autocomplete' => 'off', 'value' => '', 'testid' => 'amount', 'hint' => 'What '.$name.' is to get for this class in all, in '.$line->amount->currency.'.'])
        @include('admin.shared.field', ['form' => $form, 'field' => 'reason', 'name' => 'reason', 'label' => 'Reason', 'type' => 'textarea', 'required' => true, 'value' => '', 'testid' => 'reason'])
    </x-modal-page>
</x-layouts.admin>
