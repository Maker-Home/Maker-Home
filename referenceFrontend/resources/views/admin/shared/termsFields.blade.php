{{--
    The group Registration and cancellation of a program's form, a class's and a session's
    (App\Support\Admin\Sessions\TermsForm, docs/design.md EVT-1, EVT-7, EVT-43), one table of the deadlines
    before the start (<x-field-table>), in this order: Registration closes, Switch pricing level and Cancel
    for a full refund, each a time before the start (<x-time-before>), and Cancellation fee after deadline,
    a percent, the API's `cancellationFeePercent` (TermsForm::FEE). That row stands only while Cancel for a
    full refund is empty or above 0 (<x-fits> notZero), kept so as the person types, since nothing comes after
    a deadline at the start; with script off it stands as drawn.

    The switch Use the organization's settings (TermsForm::FOLLOWS) heads the table, its hidden `0` before
    it. It is drawn on where the record follows the setting in every row that has one (Registration closes,
    Switch pricing level where it is drawn, Cancel for a full refund, Cancellation fee after deadline, and
    the tick Refund materials fee where it is drawn), as a new program's and a new session's, and a new
    class's whose program holds none; off otherwise; and as it was sent where the form is drawn again. On, those rows are drawn disabled, each showing the setting's
    value (App\Http\Controllers\Admin\Sessions\SessionTermsDefaults), Switch pricing level empty with "Not
    allowed" where the setting allows no switching, and the kit's rule (<x-fits> enabledWhen, an unticked
    switch being `name:` with an empty value) enables them while it is turned off, which leaves the
    settings' values in them as a start. A person who may not read the settings sees them empty, with the
    switch's words that they are set on the Session settings page. Off, each is the record's own: the value it
    holds, or the setting's where it holds none; Switch pricing level left empty allows none.

    The row Cancel for a full refund carries the tick Refund materials fee after its field where
    $materialsFee is given: ticked, a cancel after that deadline still refunds the materials fee less the
    cancellation fee; unticked, the fee is kept whole. It follows the switch as the rows do, in a fieldset
    of its own: on, it is drawn disabled, ticked or not as the setting `sessionKeepsMaterialsFee` says, and
    unticked for a person who may not read the settings. The tick sends `keepsMaterialsFee` as the API names
    it, the other way round: a hidden `1` (kept) first, and the tick's `0` (refunded) after it, which wins
    where it is ticked. $form and $faults are the form's; $closes, $cancel and $refund the values the record holds,
    each null for the organization's setting, $refund as the API's `cancellationFeePercent`. $optionChange,
    where given, draws the row Switch pricing level: `hours`, what the record holds, null for none;
    `allowed`, false where the record allows no switching, true where not given; and
    `shownWhen` and `current`, the choice it stands for, as a session's while no program is chosen
    (<x-fits>). $materialsFee, where given, draws the tick: `keepsFee`, '1' or '0', whether the record keeps
    the fee, '0' drawing the tick ticked, or '' where it holds none, for the setting; and `shownWhen` and
    `current` as the row's above. A class's are its
    program's, and its form draws neither. $classLine, where given, is a class's or a program's words under the
    legend, before the line about the settings. $fromLabel, where given, is the line in its place, on an
    session started from another: no switch is drawn, and a row left empty is the session's it starts from.
    $programSwitch, where not null, draws a session's page's switch Use the program's terms, on where it is
    true (its three terms equal the program's as they stand now), and off the session's own, each shown as
    the session holds it, or the setting's where it holds none; $programTermsWords, where given, is the
    program's terms in words, said under the switch. $followsProgram draws New session's switch of the
    same name, on from the start. $lineWords, where given, is the whole line in place of the class's or program's words and the line about
    the settings, the switch drawn as ever, as on a new program's fields of New session.
    $startWord names what starts in the table's heading, session, and $recordWord what the form is
    of in the line, program, class or session, class where not given. $shownWhen, where given, is the
    choice the group is shown for, as a session's while people register here, and $shownCurrent that choice
    as the form is drawn. $noPermission draws the whole group disabled with the kit's sentence.
--}}
@use('App\Support\Admin\Sessions\PricingLevelForm')
@use('App\Support\Admin\Sessions\TermsForm')
@use('App\Support\Kit\TimeBefore')
@inject('termsDefaults', 'App\Http\Controllers\Admin\Sessions\SessionTermsDefaults')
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
    $switchName = $group !== null ? $group.'['.TermsForm::FOLLOWS.']' : TermsForm::FOLLOWS;
    $switched = $fromLabel === null;
    $redrawn = $form !== null && $faults instanceof \App\Support\Admin\FormFaults && $faults->form === $form;
    $sentSwitch = $redrawn ? old(($group !== null ? $group.'.' : '').TermsForm::FOLLOWS) : null;
    $changeAllowed = $optionChange === null || ($optionChange['allowed'] ?? true) !== false;
    $changeFollows = $optionChange === null || ($changeAllowed && $optionChange['hours'] === null);
    $feeFollows = $materialsFee === null || $materialsFee['keepsFee'] === '';
    $follows = $switched && (is_string($sentSwitch) ? $sentSwitch === '1' : ($programSwitch ?? ($followsProgram || ($closes === null && $cancel === null && $refund === null && $changeFollows && $feeFollows))));
    $ofProgram = $followsProgram || $programSwitch !== null;
    $defaults = $switched ? $termsDefaults->values() : array_fill_keys(array_keys(\App\Http\Controllers\Admin\Sessions\SessionTermsDefaults::SETTINGS), null);
    $shown = [
        TermsForm::CLOSES => $closes ?? $defaults[TermsForm::CLOSES],
        TermsForm::CHANGE => $optionChange === null ? null : ($follows || ($switched && $changeFollows) ? $defaults[TermsForm::CHANGE] : ($changeAllowed ? $optionChange['hours'] : null)),
        TermsForm::CANCEL => $cancel ?? $defaults[TermsForm::CANCEL],
        TermsForm::FEE => $refund ?? $defaults[TermsForm::FEE],
    ];
    $notAllowed = $switched && $shown[TermsForm::CHANGE] === null && ($termsDefaults->readable() || ! $follows) ? 'Not allowed' : null;
    // The tick shows whether the fee is kept: the setting's while the switch is on or the record holds none, null where it was not read.
    $keepsShown = $materialsFee === null ? null : ($follows || $feeFollows ? $termsDefaults->keepsFee() : $materialsFee['keepsFee'] === '1');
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
                         :hint="$programTermsWords !== null ? 'The program\'s are: '.$programTermsWords.'.' : ($ofProgram || $termsDefaults->readable() ? null : 'Set on the Session settings page.')" :testid="$ofProgram ? 'termsFollowProgram' : 'termsFollows'" />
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
                        {{-- Drawn from keepsFee alone, which the form's view reads from what was sent where it was: a form drawn again keeping nothing typed draws the record's. --}}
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
