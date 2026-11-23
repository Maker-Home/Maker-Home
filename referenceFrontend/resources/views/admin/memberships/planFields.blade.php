{{--
    A plan's fields for the form $form, named as the plan operations name them, its description among them,
    in plain text, which the join page shows; the price is typed in whole
    units of its currency and sent in minor units, the grace period typed in days and sent in seconds.
    $plan is the plan they start from, or null for a new one. With $drawn true the form also carries each
    value the page was drawn with, so that only what was typed otherwise is sent
    (App\Http\Controllers\Admin\Memberships\PlanInput::toChange()): where the form is drawn again from
    what was sent with its tag (App\Support\Admin\RecordTags::keptFromSending()), the values it was sent with.
--}}
@use('App\ApiClient\PlanTerm')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyAmount')
@use('App\Http\Controllers\Admin\Memberships\PlanInput')
@use('App\Support\Admin\RecordTags')
@inject('organization', 'App\Services\Admin\OrganizationTime')
@php
    // The currency is the organization's, set once in Settings: a plan's own stands where it has a price already.
    $planCurrency = $plan?->price->currency ?? ($organization->organization()?->currency ?? '');
    $term = $plan === null ? '' : ($plan->term instanceof \BackedEnum ? $plan->term->value : $plan->term);
    $chosenTerm = $faults->form === $form ? old('term', $term) : $term;
    $chosenTerm = is_string($chosenTerm) ? $chosenTerm : '';
    $terms = [];
    foreach (PlanTerm::cases() as $case) {
        $terms[$case->value] = MembershipWords::renews($case);
    }
    $flag = static fn (string $field): bool => $faults->form === $form ? (bool) old($field, false) : ($plan !== null && $plan->{$field});
    $price = $plan === null ? '' : MoneyAmount::typed($plan->price->amount, $plan->price->currency);
    $graceDays = $plan === null ? '' : (string) intdiv($plan->gracePeriodSeconds, PlanInput::DAY);
@endphp
@if (($drawn ?? false) && $plan !== null)
    @php
        // Drawn again from what was sent with its tag, the form carries the values it was sent with as drawn.
        $sentDrawn = RecordTags::keptFromSending(request(), $form) ? old(PlanInput::DRAWN) : null;
        $drawnValues = is_array($sentDrawn) ? \Illuminate\Support\Arr::dot($sentDrawn) : [
            'name' => $plan->name, 'price.amount' => $price, 'price.currency' => $plan->price->currency, 'term' => $term,
            'peopleCovered' => (string) $plan->peopleCovered, 'gracePeriodDays' => $graceDays, 'description' => $plan->description ?? '',
        ] + array_combine(PlanInput::FLAGS, array_map(static fn (string $field): string => $plan->{$field} ? '1' : '0', PlanInput::FLAGS));
    @endphp
    @foreach ($drawnValues as $key => $value)
        <input type="hidden" name="{{ PlanInput::DRAWN }}[{{ implode('][', explode('.', (string) $key)) }}]" value="{{ is_scalar($value) ? $value : '' }}">
    @endforeach
@endif
@include('admin.shared.field', ['field' => 'name', 'name' => 'name', 'label' => 'Name', 'required' => true, 'autocomplete' => 'off', 'value' => $plan?->name ?? ''])
@include('admin.shared.field', ['field' => 'description', 'name' => 'description', 'label' => 'Description', 'type' => 'textarea', 'rows' => 4, 'hint' => 'What the plan is and who it is for, shown on the join page. Plain text.', 'value' => $plan?->description ?? ''])
<div class="row g-3">
    <div class="col-12 col-md-6">
        @include('admin.shared.field', ['field' => 'price.amount', 'name' => 'price[amount]', 'label' => 'Price', 'required' => true, 'autocomplete' => 'off', 'hint' => 'For each month or year, such as 25.00.', 'value' => $price])
    </div>
    <div class="col-12 col-md-6">
        @if ($planCurrency !== '')
            <input type="hidden" name="price[currency]" value="{{ $planCurrency }}">
        @else
            @include('admin.shared.field', ['field' => 'price.currency', 'name' => 'price[currency]', 'label' => 'Currency', 'required' => true, 'autocomplete' => 'off', 'hint' => 'Three letters, such as USD.', 'value' => $plan?->price->currency ?? ''])
        @endif
    </div>
</div>
<div class="mb-3">
    <x-choices name="term" :id="$form.'-term'" label="Renews" :choices="$terms" :value="$chosenTerm" />
    @if ($faults->fieldFor($form, 'term') !== null)
        <div class="invalid-feedback d-block" data-testid="termFault">{{ $faults->fieldFor($form, 'term') }}</div>
    @endif
</div>
<div class="row g-3">
    <div class="col-12 col-md-6">
        @include('admin.shared.field', ['field' => 'peopleCovered', 'name' => 'peopleCovered', 'label' => 'People it covers', 'type' => 'number', 'required' => true, 'value' => $plan === null ? '1' : (string) $plan->peopleCovered])
    </div>
    <div class="col-12 col-md-6">
        @include('admin.shared.field', ['field' => 'gracePeriodDays', 'apiField' => 'gracePeriodSeconds', 'name' => 'gracePeriodDays', 'label' => 'Grace period, in days', 'type' => 'number', 'required' => true, 'hint' => 'How many days a membership still counts after a missed payment.', 'value' => $graceDays])
    </div>
</div>
@foreach (['needsApproval' => 'An admin approves each new membership before it starts', 'publicCanBuy' => 'Anyone can join on it. Left off, only an admin can assign it'] as $field => $label)
    <label class="form-check">
        <input class="form-check-input" type="checkbox" name="{{ $field }}" value="1" @checked($flag($field))>
        <span class="form-check-label">{{ $label }}</span>
    </label>
@endforeach
