{{--
    The question every agreement form asks (App\Http\Controllers\Admin\Documents\AgreementInput, AGR-3,
    W-18): whether signatures expire with time, and where they do, the days a signature counts, which
    formFits.js shows only while "yes" is chosen; with script off it always shows. $form is the form's
    name, as its refusal names it, and $days the days the agreement says now, null for signatures that
    never expire, so "no" is chosen to start with for a new agreement and for one that never expires. After a
    refusal the choice sent is put back, or the document's own where the group was not sent.
--}}
@use('App\Http\Controllers\Admin\Documents\AgreementInput')
@php
    $typed = $faults->form === $form;
    $expires = (string) ($typed ? old(AgreementInput::EXPIRES, $days === null ? 'no' : 'yes') : ($days === null ? 'no' : 'yes'));
@endphp
<x-choices class="mb-3" :name="AgreementInput::EXPIRES" :id="$form.'-expires'" label="Do signatures expire?" stacked :hide-label="false"
           :choices="['no' => 'No, a signature never expires', 'yes' => 'Yes, after a number of days']" :value="$expires === 'yes' ? 'yes' : 'no'"
           hint="Most agreements do not expire. Choose yes only where a person must sign again after a time." />
<div class="mt-2" data-mh-shown-when="{{ AgreementInput::EXPIRES }}:yes">
    <x-field :form="$form" :faults="$faults" :field="AgreementInput::DAYS" :name="AgreementInput::DAYS" label="Days a signature counts" type="number" width="short" :value="$days === null ? '' : (string) $days" hint="A person is current while their signature is younger than this. A change counts for every signature, old ones too." autocomplete="off" />
</div>
