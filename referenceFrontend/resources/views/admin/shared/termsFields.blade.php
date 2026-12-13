{{--
    The group Registration and cancellation of a course's form, a class's and a general event's
    (App\Support\Admin\Events\TermsForm, docs/design.md EVT-1, EVT-7, EVT-43), one table of the deadlines
    before the start (<x-field-table>), in this order: Registration closes, Options can still be changed and
    Cancel for a full refund, each a time before the start (<x-time-before>), and Refunded after that, until
    the start, a percent; under the table, the tick that keeps the materials fee once options can no longer
    be changed. $form and $faults are the form's; $closes, $cancel and $refund the values the record holds,
    each null for the organization's setting. A row left empty follows the setting, which its field shows
    grey in the row's unit where the person may read the settings (App\Http\Controllers\Admin\Events\EventTermsDefaults).
    $optionChange, where given, draws the row of the change of option and the tick: `hours`, what the record
    holds, null for none; `keepsFee`, '1' or '0', whether the tick is drawn ticked; and `shownWhen` and
    `current`, the choice they stand for, as a general event's while no course is chosen (<x-fits>). A class's
    are its course's, and its form draws neither. $classLine, where given, is a class's or a course's words
    under the legend, before the line about the setting. $fromLabel, where given, is the line in its place:
    a row left empty is the event's it starts from, and no row is drawn grey. $startWord names what starts in
    the table's heading, class or event. $shownWhen, where given, is the choice the group is shown for, as
    an event's while people register here, and $shownCurrent that choice as the form is drawn. $noPermission
    draws the whole group disabled with the kit's sentence.
--}}
@use('App\Support\Admin\Events\PricingLevelForm')
@use('App\Support\Admin\Events\TermsForm')
@inject('termsDefaults', 'App\Http\Controllers\Admin\Events\EventTermsDefaults')
@php
    $classLine ??= null;
    $fromLabel ??= null;
    $shownWhen ??= null;
    $shownCurrent ??= null;
    $optionChange ??= null;
    $startWord ??= 'class';
    $noPermission ??= false;
    $defaults = $fromLabel === null ? $termsDefaults->values() : array_fill_keys([TermsForm::CLOSES, TermsForm::CANCEL, TermsForm::REFUND], null);
    $line = $fromLabel ?? trim(($classLine ?? '').' A row left empty follows the organization\'s setting, shown grey.');
@endphp
<x-field-table label="Registration and cancellation" :line="$line" :headings="['Before the '.$startWord.' starts', 'Until']" :no-permission="$noPermission"
               :shown-when="$shownWhen" :current="$shownCurrent" testid="termsFields">
    <x-field-table.row label="Registration closes" testid="termsClosesRow">
        <x-time-before :form="$form" :faults="$faults" :field="TermsForm::CLOSES" label="Registration closes" :hours="$closes" :placeholder-hours="$defaults[TermsForm::CLOSES]" after="before" hide-label testid="termsCloses" />
    </x-field-table.row>
    @if ($optionChange !== null)
        <x-field-table.row label="Options can still be changed" testid="termsOptionChangeRow" :shown-when="$optionChange['shownWhen'] ?? null" :current="$optionChange['current'] ?? null">
            <x-time-before :form="$form" :faults="$faults" :field="TermsForm::CHANGE" label="Options can still be changed" :hours="$optionChange['hours']" placeholder="—" after="before" hide-label testid="termsOptionChange" />
        </x-field-table.row>
    @endif
    <x-field-table.row label="Cancel for a full refund" testid="termsCancelRow">
        <x-time-before :form="$form" :faults="$faults" :field="TermsForm::CANCEL" label="Cancel for a full refund" :hours="$cancel" :placeholder-hours="$defaults[TermsForm::CANCEL]" after="before" hide-label testid="termsCancel" />
    </x-field-table.row>
    <x-field-table.row label="Refunded after that, until the start" testid="termsRefundRow">
        <x-field :form="$form" :faults="$faults" :field="TermsForm::REFUND" label="Refunded after that, until the start" type="number" width="short" min="0" max="100" :value="$refund === null ? '' : (string) $refund"
                 :placeholder="$defaults[TermsForm::REFUND] === null ? null : (string) $defaults[TermsForm::REFUND]" hide-label testid="termsRefund">
            <x-slot:suffix><span class="input-group-text">%</span></x-slot:suffix>
        </x-field>
    </x-field-table.row>
    @if ($optionChange !== null)
        <x-slot:after>
            <x-fits :when="$optionChange['shownWhen'] ?? null" :current="$optionChange['current'] ?? null" data-testid="keepsMaterialsFee">
                <input type="hidden" name="{{ PricingLevelForm::KEEPS_FEE }}" value="0">
                <x-field :form="$form" :faults="$faults" :field="PricingLevelForm::KEEPS_FEE" label="Keep the materials fee once options can no longer be changed" type="checkbox" value="1"
                         :checked="$optionChange['keepsFee'] === '1'" :hint="PricingLevelForm::KEEPS_FEE_HINT" testid="keepsMaterialsFeeTick" />
            </x-fits>
        </x-slot:after>
    @endif
</x-field-table>
