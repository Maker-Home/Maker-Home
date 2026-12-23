{{--
    The group Registration and cancellation of a program's form, a class's and a session's: one table of the
    deadlines before the start, Registration closes, Switch pricing level, Cancel for a full refund with the
    tick Refund materials fee, and Cancellation fee after deadline, headed by the switch Use the organization's
    settings (EVT-1, EVT-7, EVT-43). $form and $faults are the form's; $closes, $cancel and $refund the values
    the record holds, each null for the organization's setting; $inForce the terms in force, the record's
    effective terms or the organization's setting for a new program, so no page reads a setting to draw them,
    null drawing the rows empty with the words that they are set on the Session settings page; $optionChange,
    where given, draws the row Switch pricing level, `hours`, `allowed`, `shownWhen` and `current`;
    $materialsFee, where given, draws the tick, `keepsFee` '1' or '0' or '' for the setting, with `shownWhen`
    and `current`, a class's form drawing neither since they are its program's; $classLine a class's or a
    program's words under the legend; $fromLabel the line in its place on a session started from another, when
    no switch is drawn and a row left empty is that session's; $programSwitch, where not null, a session's
    page's switch Use the program's terms, on where its three terms equal the program's as they stand now, with
    $programTermsWords the program's terms in words under it; $followsProgram New session's switch of the same
    name, on from the start; $lineWords the whole line in place of the words and the line about the settings;
    $startWord what starts in the table's heading and $recordWord what the form is of; $shownWhen and
    $shownCurrent the choice the group is shown for and that choice as drawn; $noPermission draws the whole
    group disabled with the kit's sentence. The switch, after its hidden `0`, is on where the record follows the
    setting in every row that has one, and as sent where the form is drawn again; on, the rows show the value in
    force disabled, Switch pricing level empty with "Not allowed" where none is allowed, and off, each is the
    record's own. The fee row stands only while Cancel for a full refund is empty or above 0, since nothing
    comes after a deadline at the start. The tick sends the API's field the other way round, a hidden `1` for
    kept and the tick's `0` for refunded, which wins where it is ticked.
--}}
@use('App\Support\Admin\Sessions\PricingLevelForm')
@use('App\Support\Admin\Sessions\TermsForm')
@use('App\Support\Kit\TimeBefore')
@php
    $classLine ??= null;
    $fromLabel ??= null;
    $lineWords ??= null;
    $shownWhen ??= null;
    $shownCurrent ??= null;
    $optionChange ??= null;
    $materialsFee ??= null;
    $startWord ??= 'session';
    $recordWord ??= 'class';
    $noPermission ??= false;
    $followsProgram ??= false;
    $programSwitch ??= null;
    $programTermsWords ??= null;
    $group ??= null;
    $inForce ??= null;
    $switchName = $group !== null ? $group.'['.TermsForm::FOLLOWS.']' : TermsForm::FOLLOWS;
    $switched = $fromLabel === null;
    $redrawn = $form !== null && $faults instanceof \App\Support\Admin\FormFaults && $faults->form === $form;
    $sentSwitch = $redrawn ? old(($group !== null ? $group.'.' : '').TermsForm::FOLLOWS) : null;
    $changeAllowed = $optionChange === null || ($optionChange['allowed'] ?? true) !== false;
    $changeFollows = $optionChange === null || ($changeAllowed && $optionChange['hours'] === null);
    $feeFollows = $materialsFee === null || $materialsFee['keepsFee'] === '';
    $follows = $switched && (is_string($sentSwitch) ? $sentSwitch === '1' : ($programSwitch ?? ($followsProgram || ($closes === null && $cancel === null && $refund === null && $changeFollows && $feeFollows))));
    $ofProgram = $followsProgram || $programSwitch !== null;
    $defaults = $switched && $inForce !== null ? $inForce->values : array_fill_keys([TermsForm::CLOSES, TermsForm::CHANGE, TermsForm::CANCEL, TermsForm::FEE], null);
    $shown = [
        TermsForm::CLOSES => $closes ?? $defaults[TermsForm::CLOSES],
        TermsForm::CHANGE => $optionChange === null ? null : ($follows || ($switched && $changeFollows) ? $defaults[TermsForm::CHANGE] : ($changeAllowed ? $optionChange['hours'] : null)),
        TermsForm::CANCEL => $cancel ?? $defaults[TermsForm::CANCEL],
        TermsForm::FEE => $refund ?? $defaults[TermsForm::FEE],
    ];
    $notAllowed = $switched && $shown[TermsForm::CHANGE] === null && ($inForce !== null || ! $follows) ? 'Not allowed' : null;
    // The tick shows whether the fee is kept: the one in force while the switch is on or the record holds none, null where none was given.
    $keepsShown = $materialsFee === null ? null : ($follows || $feeFollows ? $inForce?->keepsFee : $materialsFee['keepsFee'] === '1');
    $line = $fromLabel ?? $lineWords ?? match (true) {
        $followsProgram => 'A new session starts with the program\'s terms. Switch it off to set this session\'s own.',
        $programSwitch !== null => 'Switch it off to set this session\'s own; switched on, it takes the program\'s.',
        default => trim(($classLine ?? '').' Set on the Session settings page; switch it off to set this '.$recordWord.'\'s own.'),
    };
    $enabledWhen = $switched ? $switchName.':' : null;
    $switchNow = $follows ? '1' : '';
    $cancelAmount = ($group !== null ? $group.'['.TermsForm::CANCEL.']' : TermsForm::CANCEL).'['.TimeBefore::AMOUNT.']';
    $cancelTyped = $redrawn ? old(($group !== null ? $group.'.' : '').TermsForm::CANCEL.'.'.TimeBefore::AMOUNT) : null;
    $cancelDrawn = is_string($cancelTyped) ? $cancelTyped : TimeBefore::drawn($shown[TermsForm::CANCEL])[TimeBefore::AMOUNT];
    $keepsFeeFault = $form !== null && $faults instanceof \App\Support\Admin\FormFaults ? $faults->fieldFor($form, PricingLevelForm::KEEPS_FEE) : null;
@endphp
<x-field-table label="Registration and cancellation" :line="$line" :headings="['Before the '.$startWord.' starts', 'Until']" :no-permission="$noPermission"
               :shown-when="$shownWhen" :current="$shownCurrent" :testid="$ofProgram ? 'sessionTermsFields' : 'termsFields'">
    @if ($switched)
        <x-slot:top>
            <div class="mb-2">
                <input type="hidden" name="{{ $switchName }}" value="0">
                <x-field :form="$form" :faults="$faults" :field="($group !== null ? $group.'.' : '').TermsForm::FOLLOWS" :label="$ofProgram ? 'Use the program\'s terms' : 'Use the organization\'s settings'" type="switch" value="1" :checked="$follows"
                         :hint="$programTermsWords !== null ? 'The program\'s are: '.$programTermsWords.'.' : ($ofProgram || $inForce !== null ? null : 'Set on the Session settings page.')" :testid="$ofProgram ? 'termsFollowProgram' : 'termsFollows'" />
            </div>
        </x-slot:top>
    @endif
    <x-field-table.row label="Registration closes" testid="termsClosesRow">
        <x-fits as="fieldset" :enabled-when="$enabledWhen" :current="$switchNow" data-testid="termsClosesFollowed">
            <x-time-before :form="$form" :faults="$faults" :field="TermsForm::CLOSES" :group="$group" label="Registration closes" :hours="$shown[TermsForm::CLOSES]" after="before" hide-label testid="termsCloses" />
        </x-fits>
    </x-field-table.row>
    @if ($optionChange !== null)
        <x-field-table.row label="Switch pricing level" testid="termsOptionChangeRow" :shown-when="$optionChange['shownWhen'] ?? null" :current="$optionChange['current'] ?? null">
            <x-fits as="fieldset" :enabled-when="$enabledWhen" :current="$switchNow" data-testid="termsOptionChangeFollowed">
                <x-time-before :form="$form" :faults="$faults" :field="TermsForm::CHANGE" :group="$group" label="Switch pricing level" :hours="$shown[TermsForm::CHANGE]" placeholder="—" :hint="$notAllowed" after="before" hide-label testid="termsOptionChange" />
            </x-fits>
        </x-field-table.row>
    @endif
    <x-field-table.row label="Cancel for a full refund" testid="termsCancelRow">
        <x-fits as="fieldset" :enabled-when="$enabledWhen" :current="$switchNow" data-testid="termsCancelFollowed">
            <x-time-before :form="$form" :faults="$faults" :field="TermsForm::CANCEL" :group="$group" label="Cancel for a full refund" :hours="$shown[TermsForm::CANCEL]" after="before" hide-label testid="termsCancel" />
        </x-fits>
        @if ($materialsFee !== null)
            <x-slot:tick>
                <x-fits :when="$materialsFee['shownWhen'] ?? null" :current="$materialsFee['current'] ?? null">
                    <x-fits as="fieldset" :enabled-when="$enabledWhen" :current="$switchNow" data-testid="keepsMaterialsFeeFollowed">
                        <input type="hidden" name="{{ PricingLevelForm::KEEPS_FEE }}" value="1">
                        {{-- Drawn from keepsFee alone, which the form's view reads from what was sent when there is any: a form drawn again keeping nothing typed draws the record's. --}}
                        <x-field :field="PricingLevelForm::KEEPS_FEE" :id="($form !== null ? $form.'-' : '').PricingLevelForm::KEEPS_FEE" :error="$keepsFeeFault" label="Refund materials fee" type="checkbox" value="0"
                                 :checked="$keepsShown === false" :hint="PricingLevelForm::KEEPS_FEE_HINT" testid="keepsMaterialsFeeTick" />
                    </x-fits>
                </x-fits>
            </x-slot:tick>
        @endif
    </x-field-table.row>
    <x-field-table.row label="Cancellation fee after deadline" testid="termsFeeRow" :not-zero="$cancelAmount" :current="$cancelDrawn">
        <x-fits as="fieldset" :enabled-when="$enabledWhen" :current="$switchNow" data-testid="termsFeeFollowed">
            <x-field :form="$form" :faults="$faults" :field="($group !== null ? $group.'.' : '').TermsForm::FEE" :api-field="TermsForm::FEE" label="Cancellation fee after deadline" type="number" width="short" min="0" max="100"
                     :value="$shown[TermsForm::FEE] === null ? '' : (string) $shown[TermsForm::FEE]" hide-label testid="termsFee">
                <x-slot:suffix><span class="input-group-text">%</span></x-slot:suffix>
            </x-field>
        </x-fits>
    </x-field-table.row>
</x-field-table>
