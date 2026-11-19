{{--
    Assigning a membership (App\Http\Controllers\Admin\Memberships\ShowAssignMembership, MEM-11, D309): $person
    is the person it is for, and $plans the plans the API gave, with $plansRefusal where it refused (a
    dropdown, since a plan is one of as many as the organization keeps). Payment is one of two choices:
    paid by the member, or sponsored, without charge; Reason and Ends on are for a sponsored membership and
    are sent only for one: formFits.js hides them while Paid by the member is chosen, and with script off
    they show with their hints. $idempotencyKey is the key the form sends, so a second press assigns no second
    membership. It is a form's own page (<x-modal-page>): the person's page opens it in a modal, and it is a
    page of its own with script off.
--}}
@use('App\Http\Controllers\Admin\Memberships\AssignMembership')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = AssignMembership::FORM;
    $payment = $faults->form === $form ? old('withoutCharge') : null;
    $paymentFault = $faults->fieldFor($form, 'withoutCharge');
    $payments = [
        AssignMembership::PAID => ['Paid by the member', 'An invoice for the first term is created today.'],
        AssignMembership::SPONSORED => ['Sponsored', 'No charge. It starts today.'],
    ];
@endphp
<x-layouts.admin title="Assign a membership">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    @include('admin.shared.done')
    <x-modal-page title="Assign a membership" :id="$form" testid="assignForm" save="Assign"
                  :back="route('admin.people.show', ['personId' => $person->id])"
                  :action="route('admin.people.memberships.store', ['personId' => $person->id])"
                  :refusal="$faults->refusalFor($form)">
        <x-slot:line>For {{ $person->displayName }}</x-slot:line>
        @if ($plansRefusal !== null)
            <x-refusal :refusal="$plansRefusal" />
        @endif
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <div class="mb-3">
            <label class="form-label required" for="assign-planId">Plan</label>
            <select @class(['form-select', 'is-invalid' => $faults->fieldFor($form, 'planId') !== null]) id="assign-planId" name="planId" required>
                <option value="">Choose a plan</option>
                @foreach ($plans as $plan)
                    <option value="{{ $plan->id }}" @selected(old('planId') === $plan->id)>{{ $plan->name }}</option>
                @endforeach
            </select>
            @if ($faults->fieldFor($form, 'planId') !== null)
                <div class="invalid-feedback">{{ $faults->fieldFor($form, 'planId') }}</div>
            @endif
        </div>
        <fieldset class="mb-3" data-testid="payment">
            <legend class="form-label required">Payment</legend>
            @foreach ($payments as $value => [$label, $hint])
                <label class="form-check">
                    <input @class(['form-check-input', 'is-invalid' => $paymentFault !== null]) type="radio" name="withoutCharge" value="{{ $value }}" required @checked($payment === (string) $value)>
                    <span class="form-check-label">{{ $label }}</span>
                    <span class="form-check-description">{{ $hint }}</span>
                </label>
            @endforeach
            @if ($paymentFault !== null)
                <div class="invalid-feedback d-block">{{ $paymentFault }}</div>
            @endif
        </fieldset>
        <div data-mh-shown-when="withoutCharge:{{ AssignMembership::SPONSORED }}" data-testid="sponsoredFields">
            @include('admin.shared.field', ['form' => $form, 'field' => 'reason', 'name' => 'reason', 'label' => 'Reason', 'type' => 'textarea', 'hint' => 'For a sponsored membership.'])
            @include('admin.shared.field', ['form' => $form, 'field' => 'endsOn', 'name' => 'endsOn', 'label' => 'Ends on', 'type' => 'date', 'hint' => 'For a sponsored membership. Leave empty for no end date.'])
        </div>
    </x-modal-page>
</x-layouts.admin>
