{{--
    The question the form that publishes a version of an agreement asks
    (App\Http\Controllers\Admin\Documents\AgreementInput, AGR-3): whether everyone who signed an earlier
    version must sign this one, one tick, unticked to start, and where it is ticked the day by which they
    must, shown only while the tick is ticked (<x-fits>). $form is
    the form's name, as its refusal names it, and $tomorrow the first day the day may be, in the
    organization's time zone. What was typed comes back after a refusal of this form, the tick too.
--}}
@use('App\Http\Controllers\Admin\Documents\AgreementInput')
@php
    $typed = $faults->form === $form;
    $ticked = $typed && old(AgreementInput::SIGN_AGAIN) === 'yes';
    $day = $typed ? old(AgreementInput::SIGN_AGAIN_BY, '') : '';
    $day = is_string($day) ? $day : '';
    $dayId = $form.'-'.AgreementInput::SIGN_AGAIN_BY;
    $dayFault = $faults->fieldFor($form, AgreementInput::SIGN_AGAIN_BY);
@endphp
<x-field field="signAgain" :name="AgreementInput::SIGN_AGAIN" :id="$form.'-signAgain'" label="Require everyone to sign again" type="checkbox" value="yes" :checked="$ticked" hint="Tick it where everyone who signed an earlier version must agree to this one. Leave it unticked for a correction that only matters from now on." testid="signAgain" />
<x-fits class="mb-3" :when="AgreementInput::SIGN_AGAIN.':yes'" :current="$ticked ? 'yes' : ''">
    <x-field :field="AgreementInput::SIGN_AGAIN_BY" :id="$dayId" label="By" type="date" width="short" :value="$day" :min="$tomorrow" :error="$dayFault" hint="From this day a signature of an earlier version no longer counts. Until then it still counts." testid="signAgainBy" />
</x-fits>
