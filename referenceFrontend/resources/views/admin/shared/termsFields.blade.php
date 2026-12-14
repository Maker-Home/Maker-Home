{{--
    The group Registration and cancellation of a course's form, a class's and a general event's
    (App\Support\Admin\Events\TermsForm, docs/design.md EVT-1, EVT-7, EVT-43), one table of the deadlines
    before the start (<x-field-table>), in this order: Registration closes, Switch pricing level and Cancel
    for a full refund, each a time before the start (<x-time-before>), and Cancellation fee after deadline,
    a percent, the API's `cancellationFeePercent` (TermsForm::FEE), the setting's grey too. That row stands only while Cancel for a full refund is empty or
    above 0 (<x-fits> notZero), kept so as the person types, since nothing comes after a deadline at the
    start; with script off it stands as drawn. The row Cancel for a full refund carries the tick Refund
    materials fee after its field where $materialsFee is given: ticked, a cancel after that deadline still
    refunds the materials fee less the cancellation fee; unticked, the fee is kept whole. The tick sends
    `keepsMaterialsFee` as the API names it, the other way round: a hidden `1` (kept) first, and the tick's
    `0` (refunded) after it, which wins where it is ticked. $form and $faults are the form's; $closes,
    $cancel and $refund the values the record holds, each null for the organization's setting, $refund
    as the API's `cancellationFeePercent`. A row left empty follows the setting, which its field shows grey
    in the row's unit where the person may read the settings
    (App\Http\Controllers\Admin\Events\EventTermsDefaults). $optionChange, where given, draws the row
    Switch pricing level: `hours`, what the record holds, null for none; and `shownWhen` and `current`,
    the choice it stands for, as a general event's while no course is chosen (<x-fits>). $materialsFee,
    where given, draws the tick: `keepsFee`, '1' or '0', whether the record keeps the fee, '0' drawing the
    tick ticked; and `shownWhen` and `current` as the row's above.
    A class's are its course's, and its form draws neither. $classLine, where given, is a class's or a
    course's words under the legend, before the line about the setting. $fromLabel, where given, is the
    line in its place: a row left empty is the event's it starts from, and no row is drawn grey.
    $startWord names what starts in the table's heading, class or event. $shownWhen, where given, is the
    choice the group is shown for, as an event's while people register here, and $shownCurrent that choice
    as the form is drawn. $noPermission draws the whole group disabled with the kit's sentence.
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
    $materialsFee ??= null;
    $startWord ??= 'class';
    $noPermission ??= false;
    $defaults = $fromLabel === null ? $termsDefaults->values() : array_fill_keys([TermsForm::CLOSES, TermsForm::CANCEL, TermsForm::FEE], null);
    $line = $fromLabel ?? trim(($classLine ?? '').' A row left empty follows the organization\'s setting, shown grey.');
    $cancelAmount = TermsForm::CANCEL.'['.\App\Support\Kit\TimeBefore::AMOUNT.']';
    $cancelTyped = $form !== null && $faults instanceof \App\Support\Admin\FormFaults && $faults->form === $form ? old(TermsForm::CANCEL.'.'.\App\Support\Kit\TimeBefore::AMOUNT) : null;
    $cancelDrawn = is_string($cancelTyped) ? $cancelTyped : \App\Support\Kit\TimeBefore::drawn($cancel)[\App\Support\Kit\TimeBefore::AMOUNT];
    $feeDefault = $defaults[TermsForm::FEE];
    $keepsFeeFault = $form !== null && $faults instanceof \App\Support\Admin\FormFaults ? $faults->fieldFor($form, PricingLevelForm::KEEPS_FEE) : null;
@endphp
<x-field-table label="Registration and cancellation" :line="$line" :headings="['Before the '.$startWord.' starts', 'Until']" :no-permission="$noPermission"
               :shown-when="$shownWhen" :current="$shownCurrent" testid="termsFields">
    <x-field-table.row label="Registration closes" testid="termsClosesRow">
        <x-time-before :form="$form" :faults="$faults" :field="TermsForm::CLOSES" label="Registration closes" :hours="$closes" :placeholder-hours="$defaults[TermsForm::CLOSES]" after="before" hide-label testid="termsCloses" />
    </x-field-table.row>
    @if ($optionChange !== null)
        <x-field-table.row label="Switch pricing level" testid="termsOptionChangeRow" :shown-when="$optionChange['shownWhen'] ?? null" :current="$optionChange['current'] ?? null">
            <x-time-before :form="$form" :faults="$faults" :field="TermsForm::CHANGE" label="Switch pricing level" :hours="$optionChange['hours']" placeholder="—" after="before" hide-label testid="termsOptionChange" />
        </x-field-table.row>
    @endif
    <x-field-table.row label="Cancel for a full refund" testid="termsCancelRow">
        <x-time-before :form="$form" :faults="$faults" :field="TermsForm::CANCEL" label="Cancel for a full refund" :hours="$cancel" :placeholder-hours="$defaults[TermsForm::CANCEL]" after="before" hide-label testid="termsCancel" />
        @if ($materialsFee !== null)
            <x-slot:tick>
                <x-fits as="span" :when="$materialsFee['shownWhen'] ?? null" :current="$materialsFee['current'] ?? null">
                    <input type="hidden" name="{{ PricingLevelForm::KEEPS_FEE }}" value="1">
                    {{-- Drawn from keepsFee alone, which the form's view reads from what was sent where it was: a form drawn again keeping nothing typed draws the record's. --}}
                    <x-field :field="PricingLevelForm::KEEPS_FEE" :id="($form !== null ? $form.'-' : '').PricingLevelForm::KEEPS_FEE" :error="$keepsFeeFault" label="Refund materials fee" type="checkbox" value="0"
                             :checked="$materialsFee['keepsFee'] !== '1'" :hint="PricingLevelForm::KEEPS_FEE_HINT" testid="keepsMaterialsFeeTick" />
                </x-fits>
            </x-slot:tick>
        @endif
    </x-field-table.row>
    <x-field-table.row label="Cancellation fee after deadline" testid="termsFeeRow" :not-zero="$cancelAmount" :current="$cancelDrawn">
        <x-field :form="$form" :faults="$faults" :field="TermsForm::FEE" label="Cancellation fee after deadline" type="number" width="short" min="0" max="100"
                 :value="$refund === null ? '' : (string) $refund" :placeholder="$feeDefault === null ? null : (string) $feeDefault" hide-label testid="termsFee">
            <x-slot:suffix><span class="input-group-text">%</span></x-slot:suffix>
        </x-field>
    </x-field-table.row>
</x-field-table>
