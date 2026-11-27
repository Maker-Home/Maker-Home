{{--
    Whether a person's cancel after the time for changing their option keeps the materials fee (EVT-7), on a
    course's form and a general event's, beside the field of that time: $form names the form, $faults its
    refusal, and $value the choice drawn, '1' or '0'. A refusal of the field is drawn under it.
--}}
@use('App\Support\Admin\Events\PricingLevelForm')
<div class="mb-3">
    <x-choices :name="PricingLevelForm::KEEPS_FEE" :id="$form.'-keepsMaterialsFee'" label="Keep the materials fee after this time" :value="$value" :choices="['0' => 'No', '1' => 'Yes']" />
    <div class="form-hint">{{ PricingLevelForm::KEEPS_FEE_HINT }}</div>
    @if ($faults->fieldFor($form, PricingLevelForm::KEEPS_FEE) !== null)
        <div class="invalid-feedback d-block" data-testid="keepsMaterialsFeeRefused">{{ $faults->fieldFor($form, PricingLevelForm::KEEPS_FEE) }}</div>
    @endif
</div>
