{{--
    A plan's fields for the form $form, named as the plan operations name them, its description among them,
    in plain text, which the join page shows, and the program its first term starts after, chosen from $programs
    with None first, drawn disabled with what the plan names and the refusal of the list, or the kit's sentence,
    where $programs is null (MEM-24); the price is typed in whole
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
            PlanInput::FIRST_TERM_PROGRAM => $plan->firstTermStartsAfterProgram?->id ?? '',
        ] + array_combine(PlanInput::FLAGS, array_map(static fn (string $field): string => $plan->{$field} ? '1' : '0', PlanInput::FLAGS));
    @endphp
    @foreach ($drawnValues as $key => $value)
        <input type="hidden" name="{{ PlanInput::DRAWN }}[{{ implode('][', explode('.', (string) $key)) }}]" value="{{ is_scalar($value) ? $value : '' }}">
    @endforeach
@endif
<x-field :form="$form" :faults="$faults" field="name" label="Name" width="long" :value="$plan?->name ?? ''" required autocomplete="off" />
<x-field :form="$form" :faults="$faults" field="description" label="Description" type="textarea" :value="$plan?->description ?? ''" hint="What the plan is and who it is for, shown on the join page. Plain text." rows="4" />
<x-field-row>
    <x-field :form="$form" :faults="$faults" field="price.amount" label="Price" width="short" :value="$price" required hint="For each month or year, such as 25.00." autocomplete="off" />
    @if ($planCurrency !== '')
        <input type="hidden" name="price[currency]" value="{{ $planCurrency }}">
    @else
        <x-field :form="$form" :faults="$faults" field="price.currency" label="Currency" width="short" :value="$plan?->price->currency ?? ''" required hint="Three letters, such as USD." autocomplete="off" />
    @endif
</x-field-row>
<div class="mb-3">
    <x-choices name="term" :id="$form.'-term'" label="Renews" :choices="$terms" :value="$chosenTerm" />
    @if ($faults->fieldFor($form, 'term') !== null)
        <div class="invalid-feedback d-block" data-testid="termFault">{{ $faults->fieldFor($form, 'term') }}</div>
    @endif
</div>
<x-field :form="$form" :faults="$faults" field="peopleCovered" label="People it covers" type="number" width="short" :value="$plan === null ? '1' : (string) $plan->peopleCovered" required />
<x-field :form="$form" :faults="$faults" field="gracePeriodDays" label="Grace period, in days" type="number" width="short" :value="$graceDays" required hint="How many days a membership still counts after a missed payment." api-field="gracePeriodSeconds" />
@php
    $programChosen = (string) ($faults->form === $form ? old(PlanInput::FIRST_TERM_PROGRAM, $plan?->firstTermStartsAfterProgram?->id ?? '') : ($plan?->firstTermStartsAfterProgram?->id ?? ''));
    $programsOff = ($programs ?? null) === null ? (($programsRefused ?? null)?->message ?? \App\Support\Kit\NoPermission::WORDS) : null;
    $limitDays = $organization->organization()?->firstTermStartsWithinDays;
    $programHint = 'A new member\'s membership, and the day they are paid through, start on the day they complete this program. Until then their membership is pending: they take classes and events as a member, and nothing more is charged.'
        .($limitDays === null ? '' : " If they have not completed it within {$limitDays} days, the term starts then.");
@endphp
<x-field :form="$form" :faults="$faults" :field="PlanInput::FIRST_TERM_PROGRAM" :id="$form.'-firstTermProgram'" label="First term starts after" type="select" :disabled="($programs ?? null) === null" :hint="$programsOff ?? $programHint" testid="planFirstTermProgram">
    @if (($programs ?? null) !== null)
        <option value="">None</option>
        @if ($plan?->firstTermStartsAfterProgram !== null && ! in_array($plan->firstTermStartsAfterProgram->id, array_map(static fn (\App\ApiClient\Program $program): string => $program->id, $programs), true))
            <option value="{{ $plan->firstTermStartsAfterProgram->id }}" @selected($programChosen === $plan->firstTermStartsAfterProgram->id)>{{ $plan->firstTermStartsAfterProgram->name }}</option>
        @endif
        @foreach ($programs as $program)
            <option value="{{ $program->id }}" @selected($programChosen === $program->id)>{{ $program->name }}</option>
        @endforeach
    @else
        <option value="" selected>{{ $plan?->firstTermStartsAfterProgram?->name ?? 'None' }}</option>
    @endif
</x-field>
@foreach (['needsApproval' => 'An admin approves each new membership before it starts', 'publicCanBuy' => 'Anyone can join on it. Left off, only an admin can assign it'] as $field => $label)
    <x-field :field="$field" :id="($form ?? 'plan').'-'.$field" :label="$label" type="checkbox" value="1" :checked="$flag($field)" />
@endforeach
