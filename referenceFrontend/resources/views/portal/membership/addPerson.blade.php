{{--
    The form that adds a person to a plan that covers more than one (App\Http\Controllers\Portal\Membership\ShowAddMembershipPerson,
    MEM-2): a legal name, in one field, an email and an age group, from the organization's age groups, the adults' first, since a plan's people are adults more often than children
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
@endphp
<x-dynamic-component :component="$layout" :title="ShowAddMembershipPerson::TITLE" width="reading">
    <x-modal-page :title="ShowAddMembershipPerson::TITLE" id="addPerson" testid="addPersonForm" save="Add" :back="$back" :action="$action" :refusal="$faults->refusalFor($form)">
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $key }}">
        <x-field :form="$form" :faults="$faults" field="legalName" :label="PersonNames::LEGAL_LABEL" width="long" required :hint="PersonNames::LEGAL_HINT_OTHER" :maxlength="PersonNames::MAX_LENGTH" autocomplete="off" />
        <x-field :form="$form" :faults="$faults" field="email" label="Email" type="email" width="long" hint="Their own address. An adult is sent an invitation to it. A child may be added without one, and is sent a link to set up their own sign-in where one is given." autocomplete="off" />
        <x-field :form="$form" :faults="$faults" field="ageBand" id="addPerson-ageBand" label="Age group" type="select" width="medium" :options="array_reverse(PlanPeopleWords::groups($bands), true)" required />
    </x-modal-page>
</x-dynamic-component>
