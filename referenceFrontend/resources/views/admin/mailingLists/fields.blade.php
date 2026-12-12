{{--
    The fields of a mailing list (MSG-3), drawn inside the form of a list's page (admin.mailingLists.show) and of
    New mailing list (admin.mailingLists.new), $form the form's name. $list is the list, or null for a new one.
    Both ask its name and what it is for. A new one asks its type, Computed chosen to start with, and for a
    computed list the people it follows, one of $sets (listPeopleSets, by key, or its refusal) in its words,
    with the record a set names chosen from $records (by the type of record: its records by id, or the refusal
    of their read, when the field is drawn disabled and says the person can't see them); for a subscribed list,
    whether the public may ask to join it. Only what the type and the set chosen take stands (<x-fits>). A
    list's page asks, for a subscribed list, whether the public may ask to join
    it: its type and its people are fixed once it is made, and its page says them as text. After a refusal
    what was typed is put back.
--}}
@use('App\ApiClient\PeopleSetRecordType')
@use('App\Http\Controllers\Admin\MailingLists\MailingListInput')
@use('App\Support\Admin\MailingListWords')
@use('App\Support\Api\ShownRefusal')
@php
    $typed = $faults->form === $form;
    $type = $typed ? (string) old(MailingListInput::TYPE, '') : 'computed';
    $chosenSet = $typed ? (string) old(MailingListInput::SET, '') : '';
    $typeCurrent = $type === '' ? null : $type;
    $setCurrent = $sets instanceof ShownRefusal || $chosenSet === '' ? null : $chosenSet;
    $setFault = $faults->fieldFor($form, MailingListInput::SET_FIELD);
    $recordFault = $faults->fieldFor($form, MailingListInput::RECORD_FIELD);
    $subscribed = $list === null || $list->type === \App\ApiClient\MailingListType::Subscribed;
    $open = $typed ? old(MailingListInput::OPEN_TO_PUBLIC) === '1' : ($list?->openToPublic ?? false);
    $setsOf = static fn (PeopleSetRecordType $recordType): array => is_array($sets) ? array_keys(array_filter($sets, static fn (\App\ApiClient\MailingListPeopleSet $set): bool => $set->recordType === $recordType)) : [];
@endphp
<x-field :form="$form" :faults="$faults" :field="MailingListInput::NAME" :name="MailingListInput::NAME" label="Name" width="long" :value="$list?->name" required hint="As people read it, such as Newsletter." autocomplete="off" testid="mailingListName" />
<x-field :form="$form" :faults="$faults" :field="MailingListInput::DESCRIPTION" :name="MailingListInput::DESCRIPTION" label="Description" type="textarea" :value="$list?->description" hint="What the list is for, shown to people choosing it." testid="mailingListDescription" />
@if ($list === null)
    <x-choices class="mb-3" :name="MailingListInput::TYPE" :id="$form.'-type'" label="Type" required stacked :hide-label="false" :value="$type" :choices="['computed' => 'Computed', 'subscribed' => 'Subscribed']"
               :form="$form" :faults="$faults" :field="MailingListInput::TYPE" hint="A computed list follows the roll by itself. People join and leave a subscribed list, and confirm their address by email." />
    <x-fits :when="MailingListInput::TYPE.':computed'" :current="$typeCurrent">
        @if ($sets instanceof ShownRefusal)
            <fieldset class="mb-3" data-testid="mailingListSets">
                <legend class="form-label required">People</legend>
                <x-refusal :refusal="$sets" />
            </fieldset>
        @else
            <x-choices class="mb-3" data-testid="mailingListSets" :name="MailingListInput::SET" :id="$form.'-set'" label="People" required stacked :hide-label="false" :value="$chosenSet" :error="$setFault"
                       :choices="collect($sets)->map(static fn (\App\ApiClient\MailingListPeopleSet $set): string => MailingListWords::set($set))->all()" />
        @endif
        @foreach ($records as $recordTypeValue => $choices)
            @php
                $recordType = PeopleSetRecordType::from($recordTypeValue);
                $field = MailingListInput::recordField($recordType);
                $fieldId = $form.'-'.$field;
                $chosen = $typed ? (string) old($field, '') : '';
                $fault = $recordFault !== null && in_array($chosenSet, $setsOf($recordType), true) ? $recordFault : null;
            @endphp
            <x-fits :when="MailingListInput::SET.':'.implode(' ', $setsOf($recordType))" :current="$setCurrent" data-testid="mailingListRecord-{{ $recordTypeValue }}">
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
    </x-fits>
@endif
@if ($subscribed)
    <x-fits class="mb-3" :when="$list === null ? MailingListInput::TYPE.':subscribed' : null" :current="$typeCurrent">
        <x-field :field="MailingListInput::OPEN_TO_PUBLIC" id="mailingListOpen" label="Open to the public" type="checkbox" value="1" :checked="$open" hint="Anyone can ask to join it from the website. An address is added only after its owner confirms it from an email." />
    </x-fits>
@endif
