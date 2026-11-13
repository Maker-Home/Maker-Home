{{--
    A plan's fields for the form $form, named as the plan operations name them; the grace period is typed
    in days and sent in seconds. $plan is the plan they start from, or null for a new one.
--}}
@use('App\ApiClient\ChangePlanRequestTerm')
@use('App\Support\Admin\Words')
@php
    $term = $plan === null ? '' : ($plan->term instanceof \BackedEnum ? $plan->term->value : $plan->term);
    $chosenTerm = $faults->form === $form ? old('term', $term) : $term;
    $flag = static fn (string $field): bool => $faults->form === $form ? (bool) old($field, false) : ($plan !== null && $plan->{$field});
@endphp
@include('admin.shared.field', ['field' => 'name', 'name' => 'name', 'label' => 'Name', 'required' => true, 'autocomplete' => 'off', 'value' => $plan?->name ?? ''])
<div class="row g-3">
    <div class="col-12 col-md-6">
        @include('admin.shared.field', ['field' => 'price.amount', 'name' => 'price[amount]', 'label' => 'Price for one term, in minor units', 'type' => 'number', 'required' => true, 'hint' => 'A count of the currency\'s smallest unit, such as cents.', 'value' => $plan === null ? '' : (string) $plan->price->amount])
    </div>
    <div class="col-12 col-md-6">
        @include('admin.shared.field', ['field' => 'price.currency', 'name' => 'price[currency]', 'label' => 'Currency', 'required' => true, 'autocomplete' => 'off', 'hint' => 'Its three-letter code.', 'value' => $plan?->price->currency ?? ''])
    </div>
</div>
<fieldset class="mb-3">
    <legend class="form-label required">Term</legend>
    @foreach (ChangePlanRequestTerm::cases() as $case)
        <label class="form-check form-check-inline">
            <input @class(['form-check-input', 'is-invalid' => $faults->fieldFor($form, 'term') !== null]) type="radio" name="term" value="{{ $case->value }}" required @checked($chosenTerm === $case->value)>
            <span class="form-check-label">{{ Words::of($case) }}</span>
        </label>
    @endforeach
    @if ($faults->fieldFor($form, 'term') !== null)
        <div class="invalid-feedback d-block">{{ $faults->fieldFor($form, 'term') }}</div>
    @endif
</fieldset>
<div class="row g-3">
    <div class="col-12 col-md-6">
        @include('admin.shared.field', ['field' => 'peopleCovered', 'name' => 'peopleCovered', 'label' => 'People covered', 'type' => 'number', 'required' => true, 'value' => $plan === null ? '1' : (string) $plan->peopleCovered])
    </div>
    <div class="col-12 col-md-6">
        @include('admin.shared.field', ['field' => 'gracePeriodDays', 'apiField' => 'gracePeriodSeconds', 'name' => 'gracePeriodDays', 'label' => 'Grace period, in days', 'type' => 'number', 'required' => true, 'value' => $plan === null ? '' : (string) intdiv($plan->gracePeriodSeconds, \App\Http\Controllers\Admin\Memberships\PlanInput::DAY)])
    </div>
</div>
@foreach (['needsApproval' => 'An admin approves a membership on it before it starts', 'allowsPause' => 'A membership on it may be paused', 'publicCanBuy' => 'The public can buy it'] as $field => $label)
    <label class="form-check">
        <input class="form-check-input" type="checkbox" name="{{ $field }}" value="1" @checked($flag($field))>
        <span class="form-check-label">{{ $label }}</span>
    </label>
@endforeach
