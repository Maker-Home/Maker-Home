{{--
    The form that makes a mailing list or changes one (App\Http\Controllers\Admin\MailingLists\ShowMailingListForm,
    MSG-3). $list is the list changed, or null for a new one. Both ask its name and what it is for. A new
    one asks its type, Computed chosen to start with, and for a computed list the people it follows, one of
    $sets (listPeopleSets, by key, or its refusal) in its words, with the record a set names chosen from
    $records (by the type of record: its records by id, or the refusal of their read, when the field is
    drawn disabled and says the person can't see them); for a subscribed list, whether the public may ask
    to join it. formFits.js shows only what the type and the set chosen take; with script off all of it
    shows. A new one carries $idempotencyKey, the key its save sends, so a second press makes no second
    list. A change asks, for a subscribed list, whether the public may ask to join it, and says that the
    type and the people are fixed. It is a form's own page (<x-modal-page>): the list and the list's page
    open it in a modal, and it is a page of its own with script off.
--}}
@use('App\ApiClient\PeopleSetRecordType')
@use('App\Http\Controllers\Admin\MailingLists\MailingListInput')
@use('App\Http\Controllers\Admin\MailingLists\SaveMailingList')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MailingListWords')
@use('App\Support\Api\ShownRefusal')
@php
    $form = SaveMailingList::FORM;
    $title = $list === null ? 'New mailing list' : 'Edit '.$list->name;
    $typed = $faults->form === $form;
    $type = $typed ? (string) old(MailingListInput::TYPE, '') : 'computed';
    $chosenSet = $typed ? (string) old(MailingListInput::SET, '') : '';
    $setFault = $faults->fieldFor($form, MailingListInput::SET_FIELD);
    $recordFault = $faults->fieldFor($form, MailingListInput::RECORD_FIELD);
    $subscribed = $list === null || $list->type === \App\ApiClient\MailingListType::Subscribed;
    $open = $typed ? old(MailingListInput::OPEN_TO_PUBLIC) === '1' : ($list?->openToPublic ?? false);
    $setsOf = static fn (PeopleSetRecordType $recordType): array => is_array($sets) ? array_keys(array_filter($sets, static fn (\App\ApiClient\MailingListPeopleSet $set): bool => $set->recordType === $recordType)) : [];
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page :title="$title" id="mailingList" testid="mailingListForm" :save="$list === null ? 'Create mailing list' : 'Save'" :method="$list === null ? 'post' : 'patch'"
                  :back="$list === null ? route('admin.mailingLists.index') : route('admin.mailingLists.show', ['mailingListId' => $list->id])"
                  :action="$list === null ? route('admin.mailingLists.add') : route('admin.mailingLists.change', ['mailingListId' => $list->id])"
                  :refusal="$faults->refusalFor($form)" :etag="\App\Support\Admin\RecordTags::forForm(request(), $form, $list?->etag)">
        <x-slot:line>{{ $list === null ? '' : 'The type and the people are fixed once the list is made.' }}</x-slot:line>
        @if ($list === null)
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @endif
        <x-field :form="$form" :faults="$faults" :field="MailingListInput::NAME" :name="MailingListInput::NAME" label="Name" :value="$list?->name" required hint="As people read it, such as Newsletter." autocomplete="off" />
        <x-field :form="$form" :faults="$faults" :field="MailingListInput::DESCRIPTION" :name="MailingListInput::DESCRIPTION" label="Description" type="textarea" :value="$list?->description" hint="What the list is for, shown to people choosing it." />
        @if ($list === null)
            <x-choices class="mb-3" :name="MailingListInput::TYPE" :id="$form.'-type'" label="Type" required stacked :hide-label="false" :value="$type" :choices="['computed' => 'Computed', 'subscribed' => 'Subscribed']"
                       :form="$form" :faults="$faults" :field="MailingListInput::TYPE" hint="A computed list follows the roll by itself. People join and leave a subscribed list, and confirm their address by email." />
            <div data-mh-shown-when="{{ MailingListInput::TYPE }}:computed">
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
                    <div data-mh-shown-when="{{ MailingListInput::SET }}:{{ implode(' ', $setsOf($recordType)) }}" data-testid="mailingListRecord-{{ $recordTypeValue }}">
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
                    </div>
                @endforeach
            </div>
        @endif
        @if ($subscribed)
            <div class="mb-3" @if ($list === null) data-mh-shown-when="{{ MailingListInput::TYPE }}:subscribed" @endif>
                <x-field :field="MailingListInput::OPEN_TO_PUBLIC" id="mailingListOpen" label="Open to the public" type="checkbox" value="1" :checked="$open" hint="Anyone can ask to join it from the website. An address is added only after its owner confirms it from an email." />
            </div>
        @endif
    </x-modal-page>
</x-layouts.admin>
