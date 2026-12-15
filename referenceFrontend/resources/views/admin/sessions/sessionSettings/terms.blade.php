{{--
    The card Registration and cancellation of the Session settings page's tab Defaults (docs/design.md ADM-21,
    EVT-7, EVT-44), inside the tab's one form: $tab the tab, $cardSettings every setting of the tab as
    readSetting answered it, by key, $maySet whether the person may change settings, and $faults the page's
    faults.

    It is the table the forms of a program, a class and a session draw (<x-field-table>), headed Before the
    class starts and Until: Registration closes, Switch pricing level and Cancel for a full refund, each a
    time before the start (<x-time-before>), and Cancellation fee after deadline, a percent. Each is required
    but Switch pricing level, drawn empty with "Not allowed" while its setting holds -1
    (SessionTermsDefaults::NO_CHANGE), which empty saves. The card carries each value as drawn (the tab's form carries each
    setting's tag), by the form's field
    (App\Http\Controllers\Admin\Sessions\SessionTermsDefaults::SETTINGS), so the tab's Save sends only the
    settings typed otherwise. Without the permission to change settings the fields are drawn disabled with the
    kit's sentence.
--}}
@use('App\Http\Controllers\Admin\Sessions\SessionTermsDefaults')
@use('App\Support\Admin\Sessions\SessionSettingCards')
@use('App\Support\Admin\Sessions\TermsForm')
@php
    $tabForm = SessionSettingCards::form($tab);
    $values = array_map(static fn (string $key): ?int => is_int($cardSettings[$key]->value) ? $cardSettings[$key]->value : null, SessionTermsDefaults::SETTINGS);
    $fee = $values[TermsForm::FEE];
    $change = $values[TermsForm::CHANGE] !== null && $values[TermsForm::CHANGE] > SessionTermsDefaults::NO_CHANGE ? $values[TermsForm::CHANGE] : null;
    $cardId = SessionSettingCards::id($card);
@endphp
<x-card title="Registration and cancellation" :id="$cardId.'Title'" :level="3" :testid="$cardId">
    @foreach (SessionTermsDefaults::SETTINGS as $field => $key)
        <input type="hidden" name="{{ SessionSettingCards::DRAWN }}[{{ $field }}]" value="{{ $values[$field] === null ? '' : (string) $values[$field] }}">
    @endforeach
    <x-field-table label="Registration and cancellation" hide-label :headings="['Before the session starts', 'Until']"
                   :no-permission="! $maySet" testid="eventTermsFields">
        <x-field-table.row label="Registration closes" testid="eventTermsClosesRow">
            <x-time-before :form="$tabForm" :faults="$faults" :field="TermsForm::CLOSES" label="Registration closes" :hours="$values[TermsForm::CLOSES]" after="before" hide-label testid="eventTermsCloses" />
        </x-field-table.row>
        <x-field-table.row label="Switch pricing level" testid="eventTermsChangeRow">
            <x-time-before :form="$tabForm" :faults="$faults" :field="TermsForm::CHANGE" label="Switch pricing level" :hours="$change" placeholder="—" :hint="$change === null ? 'Not allowed' : null" after="before" hide-label testid="eventTermsChange" />
        </x-field-table.row>
        <x-field-table.row label="Cancel for a full refund" testid="eventTermsCancelRow">
            <x-time-before :form="$tabForm" :faults="$faults" :field="TermsForm::CANCEL" label="Cancel for a full refund" :hours="$values[TermsForm::CANCEL]" after="before" hide-label testid="eventTermsCancel" />
        </x-field-table.row>
        <x-field-table.row label="Cancellation fee after deadline" testid="eventTermsFeeRow">
            <x-field :form="$tabForm" :faults="$faults" :field="TermsForm::FEE" label="Cancellation fee after deadline" type="number" width="short" min="0" max="100"
                     :value="$fee === null ? '' : (string) $fee" hide-label testid="eventTermsFee">
                <x-slot:suffix><span class="input-group-text">%</span></x-slot:suffix>
            </x-field>
        </x-field-table.row>
    </x-field-table>
</x-card>
