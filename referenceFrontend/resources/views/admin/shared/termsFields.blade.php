{{--
    The group Registration and cancellation of a course's form and an event's (App\Support\Admin\Events\TermsForm,
    docs/design.md EVT-1, EVT-3, EVT-7): Registration closes and Cancel for a full refund until, each a time
    before the start (<x-time-before>), and Refunded after that, a percent. $form and $faults are the form's;
    $closes, $cancel and $refund the values the record holds, each null for the organization's setting. Each
    hint names the setting's value where the person may read the settings (App\Http\Controllers\Admin\Events\EventTermsDefaults),
    and says that a field left empty follows it. $classLine, where given, stands under the legend: a class's
    form says the class starts with its course's terms and keeps its own. $fromLabel, where given, says that
    a field left empty is the event's it starts from. $shownWhen, where given, is the choice the group is
    shown for, as an event's while people register here, and $shownCurrent that choice as the form is drawn
    (<x-fits>).
--}}
@use('App\Http\Controllers\Public\Events\TermsWords')
@use('App\Support\Admin\Events\TermsForm')
@inject('termsDefaults', 'App\Http\Controllers\Admin\Events\EventTermsDefaults')
@php
    $classLine ??= null;
    $fromLabel ??= null;
    $shownWhen ??= null;
    $shownCurrent ??= null;
    $defaults = $termsDefaults->values();
    $setting = static fn (?string $words): string => $fromLabel ?? ('Left empty, it follows the organization\'s setting'.($words === null ? '.' : ': '.lcfirst($words).'.'));
    $closesDefault = $defaults[TermsForm::CLOSES] === null ? null : TermsWords::hoursBefore($defaults[TermsForm::CLOSES]);
    $cancelDefault = $defaults[TermsForm::CANCEL] === null ? null : TermsWords::hoursBefore($defaults[TermsForm::CANCEL]);
    $refundDefault = $defaults[TermsForm::REFUND] === null ? null : TermsWords::shareAfter($defaults[TermsForm::REFUND]);
@endphp
<x-fits as="fieldset" class="mb-3" data-testid="termsFields" :when="$shownWhen" :current="$shownCurrent">
    <legend class="form-label">Registration and cancellation</legend>
    @if ($classLine !== null)
        <p class="form-hint mt-0" data-testid="termsClassLine">{{ $classLine }}</p>
    @endif
    <x-time-before :form="$form" :faults="$faults" :field="TermsForm::CLOSES" label="Registration closes" :hours="$closes" testid="termsCloses"
                   :hint="'How long before the start registration closes. 0 closes it at the start. '.$setting($closesDefault)" />
    <x-time-before :form="$form" :faults="$faults" :field="TermsForm::CANCEL" label="Cancel for a full refund until" :hours="$cancel" testid="termsCancel"
                   :hint="'Until how long before the start a person who cancels gets back everything they paid. '.$setting($cancelDefault)" />
    <x-field :form="$form" :faults="$faults" :field="TermsForm::REFUND" label="Refunded after that" type="number" width="short" min="0" max="100" :value="$refund === null ? '' : (string) $refund" testid="termsRefund"
             :hint="'The percent of what was paid that a later cancel gets back, from 0 to 100, until the start. '.$setting($refundDefault)">
        <x-slot:suffix><span class="input-group-text">%</span></x-slot:suffix>
    </x-field>
</x-fits>
