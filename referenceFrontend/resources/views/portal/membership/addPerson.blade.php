{{--
    The form that adds a person to a plan that covers more than one (App\Http\Controllers\Portal\Membership\ShowAddMembershipPerson,
    MEM-2): a legal name, in one field, an email and an age group, from the organization's age groups
    ($bands), sending $key once to $action. It is drawn in the member's layout or the admin's ($layout), as
    the page it was opened from is, and Cancel leads back there ($back). A form's own page (<x-modal-page>),
    which Add a person in the head of the card of the plan's people opens in a modal; its save redraws the
    card (PlanPeoplePages::PART), and a refusal draws the form again with a field at fault beside it.
--}}
@use('App\Http\Controllers\Portal\Membership\ShowAddMembershipPerson')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\PersonNames')
@use('App\Support\Portal\PlanPeoplePages')
@use('App\Support\Portal\PlanPeopleWords')
@php
    $form = PlanPeoplePages::FORM;
    $bandFault = $faults->fieldFor($form, 'ageBand');
    $entered = $faults->form === $form && is_string(old('ageBand')) ? (string) old('ageBand') : '';
@endphp
<x-dynamic-component :component="$layout" :title="ShowAddMembershipPerson::TITLE" width="reading">
    <x-modal-page :title="ShowAddMembershipPerson::TITLE" id="addPerson" testid="addPersonForm" save="Add" :back="$back" :action="$action" :refusal="$faults->refusalFor($form)">
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $key }}">
        @include('admin.shared.field', ['form' => $form, 'field' => 'legalName', 'name' => 'legalName', 'label' => PersonNames::LEGAL_LABEL, 'required' => true, 'maxlength' => PersonNames::MAX_LENGTH, 'hint' => PersonNames::LEGAL_HINT_OTHER, 'autocomplete' => 'off'])
        @include('admin.shared.field', ['form' => $form, 'field' => 'email', 'name' => 'email', 'label' => 'Email', 'type' => 'email', 'autocomplete' => 'off', 'hint' => 'Their own address. An adult is sent an invitation to it. A child may be added without one, and is sent a link to set up their own sign-in where one is given.'])
        <div class="mb-3">
            <label class="form-label required" for="addPerson-ageBand">Age group</label>
            <select @class(['form-select', 'is-invalid' => $bandFault !== null]) id="addPerson-ageBand" name="ageBand" required @if ($bandFault !== null) aria-invalid="true" aria-describedby="addPerson-ageBand-error" @endif>
                @foreach (PlanPeopleWords::groups($bands) as $from => $words)
                    <option value="{{ $from }}" @selected($entered === (string) $from)>{{ $words }}</option>
                @endforeach
            </select>
            @if ($bandFault !== null)
                <div class="invalid-feedback" id="addPerson-ageBand-error">{{ $bandFault }}</div>
            @endif
        </div>
    </x-modal-page>
</x-dynamic-component>
