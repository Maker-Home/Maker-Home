{{--
    Assigning a membership (App\Http\Controllers\Admin\Memberships\ShowAssignMembership, MEM-11): $person
    is the person it is for, and $plans the plans the API gave, with $plansRefusal where it refused (a
    dropdown, since a plan is one of as many as the organization keeps);
    $idempotencyKey is the key the form sends, so a second press assigns no second membership. It is a
    form's own page (<x-modal-page>): the person's page opens it in a modal, and it is a page of its own
    with script off.
--}}
@use('App\ApiClient\AssignmentType')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\Words')
<x-layouts.admin title="Assign a membership">
    @include('admin.shared.done')
    <x-modal-page title="Assign a membership" id="assign" testid="assignForm" save="Assign it"
                  :back="route('admin.people.show', ['personId' => $person->id])"
                  :action="route('admin.people.memberships.store', ['personId' => $person->id])"
                  :refusal="$faults->refusalFor('assign')">
        <x-slot:line>For {{ $person->name }}</x-slot:line>
        @if ($plansRefusal !== null)
            <x-refusal :refusal="$plansRefusal" />
        @endif
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <div class="mb-3">
            <label class="form-label required" for="assign-planId">Plan</label>
            <select @class(['form-select', 'is-invalid' => $faults->fieldFor('assign', 'planId') !== null]) id="assign-planId" name="planId" required>
                <option value="">Choose a plan</option>
                @foreach ($plans as $plan)
                    <option value="{{ $plan->id }}" @selected(old('planId') === $plan->id)>{{ $plan->name }}</option>
                @endforeach
            </select>
            @if ($faults->fieldFor('assign', 'planId') !== null)
                <div class="invalid-feedback">{{ $faults->fieldFor('assign', 'planId') }}</div>
            @endif
            <div class="form-hint">No invoice is created for an assigned membership. The plan's other conditions for starting still apply.</div>
        </div>
        <fieldset class="mb-3">
            <legend class="form-label required">Type</legend>
            @foreach (AssignmentType::cases() as $type)
                <label class="form-check">
                    <input @class(['form-check-input', 'is-invalid' => $faults->fieldFor('assign', 'type') !== null]) type="radio" name="type" value="{{ $type->value }}" required @checked(old('type') === $type->value)>
                    <span class="form-check-label">{{ Words::of($type) }}</span>
                </label>
            @endforeach
            @if ($faults->fieldFor('assign', 'type') !== null)
                <div class="invalid-feedback d-block">{{ $faults->fieldFor('assign', 'type') }}</div>
            @endif
        </fieldset>
        @include('admin.shared.field', ['form' => 'assign', 'field' => 'reason', 'name' => 'reason', 'label' => 'Reason', 'type' => 'textarea', 'required' => true, 'hint' => 'Only admins read it.'])
        @include('admin.shared.field', ['form' => 'assign', 'field' => 'endsOn', 'name' => 'endsOn', 'label' => 'Ends on', 'type' => 'date', 'hint' => 'Leave empty for no end date.'])
    </x-modal-page>
</x-layouts.admin>
