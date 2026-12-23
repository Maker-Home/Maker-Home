{{--
    The part of the directory a directory sync follows, drawn inside the form that adds one and the form of a
    directory sync's page (SLK-4). $form is the form's name; $sets the parts of the directory by key, or their
    refusal, which says so for a person who may not see them; $records, by the type of record, the records a
    part names by id, or the refusal of their read, when the field is drawn disabled; $chosenSet the part chosen
    and $chosenRecords the record chosen in each record's field: what was typed after a refusal, the directory
    sync's own on its page, nothing on the add form. Only the record's select of the part chosen stands.
--}}
@use('App\ApiClient\PeopleSetRecordType')
@use('App\Http\Controllers\Admin\MailingLists\MailingListInput')
@use('App\Support\Admin\DirectorySyncWords')
@use('App\Support\Admin\MailingListWords')
@use('App\Support\Api\ShownRefusal')
@php
    $setFault = $faults->fieldFor($form, MailingListInput::SET_FIELD);
    $recordFault = $faults->fieldFor($form, MailingListInput::RECORD_FIELD);
    $setCurrent = $sets instanceof ShownRefusal || (string) $chosenSet === '' ? null : (string) $chosenSet;
    $setsOf = static fn (PeopleSetRecordType $recordType): array => is_array($sets) ? array_keys(array_filter($sets, static fn (\App\ApiClient\MailingListPeopleSet $set): bool => $set->recordType === $recordType)) : [];
@endphp
@if ($sets instanceof ShownRefusal)
    <fieldset class="mb-3" data-testid="directorySyncParts">
        <legend class="form-label required">Directory</legend>
        <x-refusal :refusal="DirectorySyncWords::partsRefused($sets)" />
    </fieldset>
@else
    <x-choices class="mb-3" data-testid="directorySyncParts" :name="MailingListInput::SET" :id="$form.'-set'" label="Directory" required stacked :hide-label="false"
               :choices="collect($sets)->map(static fn (?\App\ApiClient\MailingListPeopleSet $set, string $key): string => DirectorySyncWords::part($key, $set))->all()" :value="$chosenSet" :error="$setFault" />
@endif
@foreach ($records as $recordTypeValue => $choices)
    @php
        $recordType = PeopleSetRecordType::from($recordTypeValue);
        $field = MailingListInput::recordField($recordType);
        $fieldId = $form.'-'.$field;
        $chosen = $chosenRecords[$field] ?? '';
        $fault = $recordFault !== null && in_array($chosenSet, $setsOf($recordType), true) ? $recordFault : null;
    @endphp
    <x-fits :when="MailingListInput::SET.':'.implode(' ', $setsOf($recordType))" :current="$setCurrent" data-testid="directorySyncRecord-{{ $recordTypeValue }}">
        @if ($choices instanceof ShownRefusal)
            <x-field :field="$field" :id="$fieldId" :label="MailingListWords::recordLabel($recordType)" type="select" disabled :hint="MailingListWords::cannotSee($recordType)">
                <option value="">{{ MailingListWords::cannotSee($recordType) }}</option>
            </x-field>
        @else
            <x-field :field="$field" :id="$fieldId" :label="MailingListWords::recordLabel($recordType)" type="select" :error="$fault">
                <option value="">Choose one</option>
                @foreach ($choices as $recordId => $words)
                    <option value="{{ $recordId }}" @selected($chosen === (string) $recordId)>{{ $words }}</option>
                @endforeach
            </x-field>
        @endif
    </x-fits>
@endforeach
