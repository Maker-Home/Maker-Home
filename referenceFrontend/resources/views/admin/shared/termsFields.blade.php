{{--
    The group Registration and cancellation of a course's form, a class's and a general event's
    (App\Support\Admin\Events\TermsForm, docs/design.md EVT-1, EVT-7, EVT-43), one table of the deadlines
    before the start (<x-field-table>), in this order: Registration closes, Switch pricing level and Cancel
    for a full refund, each a time before the start (<x-time-before>), and Cancellation fee after deadline,
    a percent, the API's `cancellationFeePercent` (TermsForm::FEE). That row stands only while Cancel for a
    full refund is empty or above 0 (<x-fits> notZero), kept so as the person types, since nothing comes after
    a deadline at the start; with script off it stands as drawn.

    The switch Use the organization's settings (TermsForm::FOLLOWS) heads the table, its hidden `0` before
    it. It is drawn on where the record follows the setting in every row that has one (Registration closes,
    Switch pricing level where it is drawn, Cancel for a full refund, Cancellation fee after deadline), as a
    new course's and a new general event's, and a new class's whose course holds none; off otherwise; and as
    it was sent where the form is drawn again. On, those rows are drawn disabled, each showing the setting's
    value (App\Http\Controllers\Admin\Events\EventTermsDefaults), Switch pricing level empty with "Not
    allowed" where the setting allows no switching, and the kit's rule (<x-fits> enabledWhen, an unticked
    switch being `name:` with an empty value) enables them while it is turned off, which leaves the
    settings' values in them as a start. A person who may not read the settings sees them empty, with the
    switch's words that they are set on the Event settings page. Off, each is the record's own: the value it
    holds, or the setting's where it holds none; Switch pricing level left empty allows none. The tick is the
    record's own whatever the switch says.

    The row Cancel for a full refund carries the tick Refund materials fee after its field where
    $materialsFee is given: ticked, a cancel after that deadline still refunds the materials fee less the
    cancellation fee; unticked, the fee is kept whole. The tick sends `keepsMaterialsFee` as the API names it,
    the other way round: a hidden `1` (kept) first, and the tick's `0` (refunded) after it, which wins where
    it is ticked. $form and $faults are the form's; $closes, $cancel and $refund the values the record holds,
    each null for the organization's setting, $refund as the API's `cancellationFeePercent`. $optionChange,
    where given, draws the row Switch pricing level: `hours`, what the record holds, null for none;
    `allowed`, false where the record allows no switching, true where not given; and
    `shownWhen` and `current`, the choice it stands for, as a general event's while no course is chosen
    (<x-fits>). $materialsFee, where given, draws the tick: `keepsFee`, '1' or '0', whether the record keeps
    the fee, '0' drawing the tick ticked; and `shownWhen` and `current` as the row's above. A class's are its
    course's, and its form draws neither. $classLine, where given, is a class's or a course's words under the
    legend, before the line about the settings. $fromLabel, where given, is the line in its place, on an
    event started from another: no switch is drawn, and a row left empty is the event's it starts from.
    $startWord names what starts in the table's heading, class or event, and $recordWord what the form is
    of in the line, course, class or event, $startWord where not given. $shownWhen, where given, is the
    choice the group is shown for, as an event's while people register here, and $shownCurrent that choice
    as the form is drawn. $noPermission draws the whole group disabled with the kit's sentence.
--}}
@use('App\Support\Admin\Events\PricingLevelForm')
@use('App\Support\Admin\Events\TermsForm')
@use('App\Support\Kit\TimeBefore')
@inject('termsDefaults', 'App\Http\Controllers\Admin\Events\EventTermsDefaults')
@php
    $classLine ??= null;
    $fromLabel ??= null;
    $shownWhen ??= null;
    $shownCurrent ??= null;
    $optionChange ??= null;
    $materialsFee ??= null;
    $startWord ??= 'class';
    $recordWord ??= $startWord;
    $noPermission ??= false;
    $switched = $fromLabel === null;
    $redrawn = $form !== null && $faults instanceof \App\Support\Admin\FormFaults && $faults->form === $form;
    $sentSwitch = $redrawn ? old(TermsForm::FOLLOWS) : null;
    $changeAllowed = $optionChange === null || ($optionChange['allowed'] ?? true) !== false;
    $changeFollows = $optionChange === null || ($changeAllowed && $optionChange['hours'] === null);
    $follows = $switched && (is_string($sentSwitch) ? $sentSwitch === '1' : $closes === null && $cancel === null && $refund === null && $changeFollows);
    $defaults = $switched ? $termsDefaults->values() : array_fill_keys(array_keys(\App\Http\Controllers\Admin\Events\EventTermsDefaults::SETTINGS), null);
    $shown = [
        TermsForm::CLOSES => $closes ?? $defaults[TermsForm::CLOSES],
        TermsForm::CHANGE => $optionChange === null ? null : ($follows || ($switched && $changeFollows) ? $defaults[TermsForm::CHANGE] : ($changeAllowed ? $optionChange['hours'] : null)),
        TermsForm::CANCEL => $cancel ?? $defaults[TermsForm::CANCEL],
        TermsForm::FEE => $refund ?? $defaults[TermsForm::FEE],
    ];
    $notAllowed = $switched && $shown[TermsForm::CHANGE] === null && ($termsDefaults->readable() || ! $follows) ? 'Not allowed' : null;
    $ownRows = $materialsFee !== null ? ' The materials fee is always this '.$recordWord.'\'s own.' : '';
    $line = $fromLabel ?? trim(($classLine ?? '').' Set on the Event settings page; switch it off to set this '.$recordWord.'\'s own.'.$ownRows);
    $enabledWhen = $switched ? TermsForm::FOLLOWS.':' : null;
    $switchNow = $follows ? '1' : '';
    $cancelAmount = TermsForm::CANCEL.'['.TimeBefore::AMOUNT.']';
    $cancelTyped = $redrawn ? old(TermsForm::CANCEL.'.'.TimeBefore::AMOUNT) : null;
    $cancelDrawn = is_string($cancelTyped) ? $cancelTyped : TimeBefore::drawn($shown[TermsForm::CANCEL])[TimeBefore::AMOUNT];
    $keepsFeeFault = $form !== null && $faults instanceof \App\Support\Admin\FormFaults ? $faults->fieldFor($form, PricingLevelForm::KEEPS_FEE) : null;
@endphp
<x-field-table label="Registration and cancellation" :line="$line" :headings="['Before the '.$startWord.' starts', 'Until']" :no-permission="$noPermission"
               :shown-when="$shownWhen" :current="$shownCurrent" testid="termsFields">
    @if ($switched)
        <x-slot:top>
            <div class="mb-2">
                <input type="hidden" name="{{ TermsForm::FOLLOWS }}" value="0">
                <x-field :form="$form" :faults="$faults" :field="TermsForm::FOLLOWS" label="Use the organization's settings" type="switch" value="1" :checked="$follows"
                         :hint="$termsDefaults->readable() ? null : 'Set on the Event settings page.'" testid="termsFollows" />
            </div>
        </x-slot:top>
    @endif
    <x-field-table.row label="Registration closes" testid="termsClosesRow">
        <x-fits as="fieldset" :enabled-when="$enabledWhen" :current="$switchNow" data-testid="termsClosesFollowed">
            <x-time-before :form="$form" :faults="$faults" :field="TermsForm::CLOSES" label="Registration closes" :hours="$shown[TermsForm::CLOSES]" after="before" hide-label testid="termsCloses" />
        </x-fits>
    </x-field-table.row>
    @if ($optionChange !== null)
        <x-field-table.row label="Switch pricing level" testid="termsOptionChangeRow" :shown-when="$optionChange['shownWhen'] ?? null" :current="$optionChange['current'] ?? null">
            <x-fits as="fieldset" :enabled-when="$enabledWhen" :current="$switchNow" data-testid="termsOptionChangeFollowed">
                <x-time-before :form="$form" :faults="$faults" :field="TermsForm::CHANGE" label="Switch pricing level" :hours="$shown[TermsForm::CHANGE]" placeholder="—" :hint="$notAllowed" after="before" hide-label testid="termsOptionChange" />
            </x-fits>
        </x-field-table.row>
    @endif
    <x-field-table.row label="Cancel for a full refund" testid="termsCancelRow">
        <x-fits as="fieldset" :enabled-when="$enabledWhen" :current="$switchNow" data-testid="termsCancelFollowed">
            <x-time-before :form="$form" :faults="$faults" :field="TermsForm::CANCEL" label="Cancel for a full refund" :hours="$shown[TermsForm::CANCEL]" after="before" hide-label testid="termsCancel" />
        </x-fits>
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
        <x-fits as="fieldset" :enabled-when="$enabledWhen" :current="$switchNow" data-testid="termsFeeFollowed">
            <x-field :form="$form" :faults="$faults" :field="TermsForm::FEE" label="Cancellation fee after deadline" type="number" width="short" min="0" max="100"
                     :value="$shown[TermsForm::FEE] === null ? '' : (string) $shown[TermsForm::FEE]" hide-label testid="termsFee">
                <x-slot:suffix><span class="input-group-text">%</span></x-slot:suffix>
            </x-field>
        </x-fits>
    </x-field-table.row>
</x-field-table>
