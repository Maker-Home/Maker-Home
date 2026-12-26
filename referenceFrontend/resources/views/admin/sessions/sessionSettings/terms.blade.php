{{--
    The card Registration and cancellation of the Session settings page's tab Defaults, inside the tab's one
    form: the table the forms of a program, a class and a session draw, headed Before the session starts and
    Until (ADM-21, EVT-7, EVT-44). $tab is the tab, $cardSettings every setting of the tab as read, by key,
    $maySet whether the person may change settings, the fields drawn disabled with the kit's sentence where not,
    and $faults the page's faults. Registration closes, Switch pricing level and Cancel for a full refund are
    each a time before the start, the last with the tick Refund materials fee, which is the setting that keeps
    the fee the other way round, a hidden `1` and the tick's `0`; Cancellation fee after deadline is a percent.
    Each is required but Switch pricing level, drawn empty with "Not allowed" while its setting holds -1, which
    empty saves. The three times are kept in seconds and drawn in whole hours. The card carries each value as
    the setting holds it, so the tab's Save sends only the settings typed otherwise.
--}}
@use('App\Support\Admin\Sessions\SessionTermsSettings')
@use('App\Support\Admin\Sessions\PricingLevelForm')
@use('App\Support\Admin\Sessions\SessionSettingCards')
@use('App\Support\Admin\Sessions\TermsForm')
@use('App\Support\Admin\SettingWords')
@use('App\Support\Kit\TimeBefore')
@php
    $tabForm = SessionSettingCards::form($tab);
    $values = array_map(static fn (string $key): ?int => is_int($cardSettings[$key]->value) ? $cardSettings[$key]->value : null, SessionTermsSettings::SETTINGS);
    $fee = $values[TermsForm::FEE];
    $change = $values[TermsForm::CHANGE] !== null && $values[TermsForm::CHANGE] > SessionTermsSettings::NO_CHANGE ? TimeBefore::hoursOf($values[TermsForm::CHANGE]) : null;
    $keepsFee = $cardSettings[SessionTermsSettings::KEEPS_FEE]->value === true;
    $cardId = SessionSettingCards::id($card);
@endphp
<x-card title="Registration and cancellation" :id="$cardId.'Title'" :level="2" :testid="$cardId">
    @foreach (SessionTermsSettings::SETTINGS as $field => $key)
        <input type="hidden" name="{{ SessionSettingCards::DRAWN }}[{{ $field }}]" value="{{ $values[$field] === null ? '' : (string) $values[$field] }}">
    @endforeach
    <input type="hidden" name="{{ SessionSettingCards::DRAWN }}[{{ PricingLevelForm::KEEPS_FEE }}]" value="{{ SessionSettingCards::drawn($keepsFee) }}">
    <x-field-table label="Registration and cancellation" hide-label :headings="['Before the session starts', 'Until']"
                   :no-permission="! $maySet" testid="eventTermsFields">
        <x-field-table.row label="Registration closes" testid="eventTermsClosesRow">
            <x-time-before :form="$tabForm" :faults="$faults" :field="TermsForm::CLOSES" label="Registration closes" :hours="TimeBefore::hoursOf($values[TermsForm::CLOSES])" after="before" hide-label testid="eventTermsCloses" />
        </x-field-table.row>
        <x-field-table.row label="Switch pricing level" testid="eventTermsChangeRow">
            <x-time-before :form="$tabForm" :faults="$faults" :field="TermsForm::CHANGE" label="Switch pricing level" :hours="$change" placeholder="—" :hint="$change === null ? 'Not allowed' : null" after="before" hide-label testid="eventTermsChange" />
        </x-field-table.row>
        <x-field-table.row label="Cancel for a full refund" testid="eventTermsCancelRow">
            <x-time-before :form="$tabForm" :faults="$faults" :field="TermsForm::CANCEL" label="Cancel for a full refund" :hours="TimeBefore::hoursOf($values[TermsForm::CANCEL])" after="before" hide-label testid="eventTermsCancel" />
            <x-slot:tick>
                <input type="hidden" name="{{ PricingLevelForm::KEEPS_FEE }}" value="1">
                <x-field :form="$tabForm" :faults="$faults" :field="PricingLevelForm::KEEPS_FEE" :id="$cardId.'-'.PricingLevelForm::KEEPS_FEE" label="Refund materials fee" type="checkbox" value="0"
                         :checked="! $keepsFee" :hint="PricingLevelForm::KEEPS_FEE_HINT" testid="eventTermsKeepsFee" />
            </x-slot:tick>
        </x-field-table.row>
        <x-field-table.row label="Cancellation fee after deadline" testid="eventTermsFeeRow">
            <x-field :form="$tabForm" :faults="$faults" :field="TermsForm::FEE" label="Cancellation fee after deadline" type="number" width="short" min="0" max="100"
                     :value="$fee === null ? '' : (string) $fee" :hint="SettingWords::hint(SessionTermsSettings::SETTINGS[TermsForm::FEE])" hide-label testid="eventTermsFee">
                <x-slot:suffix><span class="input-group-text">%</span></x-slot:suffix>
            </x-field>
        </x-field-table.row>
    </x-field-table>
</x-card>
