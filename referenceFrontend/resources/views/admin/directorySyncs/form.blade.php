{{--
    The form that makes a channel a directory sync (App\Http\Controllers\Admin\DirectorySyncs\ShowDirectorySyncForm, SLK-4).
    Channel is an existing channel, chosen from $channels (the channels listChatChannels gave that are not
    synced yet), or a new one with its name and whether it is private, made at the one plugin of
    $pluginIds (every plugin the listed channels come from). Where they come from more than one, or none is
    listed, A new channel is drawn disabled and says to choose an existing one. People is one of $sets
    (listPeopleSets, by key, or its refusal) in its words, with the record a set names chosen from $records
    (by the type of record: its records by id, or the refusal of their read, when the field is drawn
    disabled), as the mailing list form has them. Where its address fixes the set ($fixed, from
    DirectorySyncInput::fixed()), People is one line, "People: Completed Laser cutting", and the set and its
    record are hidden fields with the mark that the form was sent fixed; a fixed set the form would not
    offer is refused above the usual choices. It carries $idempotencyKey, the key its save sends.
    formFits.js shows only what the choices take; with script off all of it shows. Where the read of the
    channels was refused ($channelsRefusal), the refusal is drawn with no form. It is a form's own page
    (<x-modal-page>): the Channels page opens it in a modal, and it is a page of its own with script off.
--}}
@use('App\ApiClient\PeopleSetRecordType')
@use('App\Http\Controllers\Admin\DirectorySyncs\AddDirectorySync')
@use('App\Http\Controllers\Admin\DirectorySyncs\DirectorySyncInput')
@use('App\Http\Controllers\Admin\MailingLists\MailingListInput')
@use('App\Support\Admin\DirectorySyncWords')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MailingListWords')
@use('App\Support\Api\ShownRefusal')
@php
    $form = AddDirectorySync::FORM;
    $typed = $faults->form === $form;
    $newOffered = count($pluginIds) === 1;
    $chosenChannel = $typed ? (string) old(DirectorySyncInput::CHANNEL, DirectorySyncInput::EXISTING) : DirectorySyncInput::EXISTING;
    $chosenChannel = $newOffered ? $chosenChannel : DirectorySyncInput::EXISTING;
    $chosenPlace = $typed ? (string) old(DirectorySyncInput::PLACE, '') : '';
    $placeFault = $faults->fieldFor($form, DirectorySyncInput::PLACE);
    $channelFault = $faults->fieldFor($form, DirectorySyncInput::CHANNEL);
    $private = $typed && old(DirectorySyncInput::PRIVATE) === '1';
    $chosenSet = $typed ? (string) old(MailingListInput::SET, '') : '';
    $setFault = $faults->fieldFor($form, MailingListInput::SET_FIELD);
    $recordFault = $faults->fieldFor($form, MailingListInput::RECORD_FIELD);
    $setsOf = static fn (PeopleSetRecordType $recordType): array => is_array($sets) ? array_keys(array_filter($sets, static fn (\App\ApiClient\MailingListPeopleSet $set): bool => $set->recordType === $recordType)) : [];
@endphp
<x-layouts.admin :title="DirectorySyncWords::ADD" width="reading">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    @if ($channelsRefusal !== null)
        <section class="mh-modal-page" data-mh-modal-body data-mh-modal-title="{{ DirectorySyncWords::ADD }}" data-mh-modal-title-id="directorySyncTitle" aria-labelledby="directorySyncTitle" data-testid="channelsUnread">
            <header class="mh-modal__header">
                <h1 class="mh-modal__title" id="directorySyncTitle">{{ DirectorySyncWords::ADD }}</h1>
            </header>
            <div class="mh-modal__answer">
                <x-refusal :refusal="$channelsRefusal" />
            </div>
            <footer class="mh-modal__actions">
                <a class="btn btn-outline-secondary" href="{{ route('admin.directorySyncs.index') }}" data-mh-modal-close>Close</a>
            </footer>
        </section>
    @else
        <x-modal-page :title="DirectorySyncWords::ADD" id="directorySync" testid="directorySyncForm" save="Add"
                      :back="route('admin.directorySyncs.index')" :action="route('admin.directorySyncs.add')" :refusal="$faults->refusalFor($form)">
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
            <fieldset class="mb-3" data-testid="channelChoice">
                <legend class="form-label required">Channel</legend>
                <label class="form-check">
                    <input class="form-check-input" type="radio" name="{{ DirectorySyncInput::CHANNEL }}" value="{{ DirectorySyncInput::EXISTING }}" @checked($chosenChannel === DirectorySyncInput::EXISTING)>
                    <span class="form-check-label">An existing channel</span>
                </label>
                <label class="form-check">
                    <input class="form-check-input" type="radio" name="{{ DirectorySyncInput::CHANNEL }}" value="{{ DirectorySyncInput::NEW }}" @checked($chosenChannel === DirectorySyncInput::NEW) @disabled(! $newOffered)
                           @unless ($newOffered) aria-describedby="directorySync-newHint" data-testid="newChannelDisabled" @endunless>
                    <span class="form-check-label">A new channel</span>
                </label>
                @unless ($newOffered)
                    <div class="form-hint" id="directorySync-newHint">{{ DirectorySyncWords::CHOOSE_EXISTING }}</div>
                @endunless
                @if ($channelFault !== null)
                    <div class="invalid-feedback d-block">{{ $channelFault }}</div>
                @endif
            </fieldset>
            <div class="mb-3" data-mh-shown-when="{{ DirectorySyncInput::CHANNEL }}:{{ DirectorySyncInput::EXISTING }}">
                <label class="form-label" for="directorySync-place">Existing channel</label>
                <select @class(['form-select', 'is-invalid' => $placeFault !== null]) id="directorySync-place" name="{{ DirectorySyncInput::PLACE }}" @if ($placeFault !== null) aria-invalid="true" aria-describedby="directorySync-place-error" @endif>
                    <option value="">{{ $channels === [] ? 'No channel to choose' : 'Choose one' }}</option>
                    @foreach ($channels as $channel)
                        <option value="{{ DirectorySyncInput::choice($channel->pluginId, $channel->place) }}" @selected($chosenPlace === DirectorySyncInput::choice($channel->pluginId, $channel->place))>{{ $channel->name }}{{ $channel->private ? ', private' : '' }}</option>
                    @endforeach
                </select>
                @if ($placeFault !== null)
                    <div class="invalid-feedback" id="directorySync-place-error">{{ $placeFault }}</div>
                @endif
            </div>
            @if ($newOffered)
                <div data-mh-shown-when="{{ DirectorySyncInput::CHANNEL }}:{{ DirectorySyncInput::NEW }}" data-testid="newChannel">
                    <input type="hidden" name="{{ DirectorySyncInput::PLUGIN }}" value="{{ $pluginIds[0] }}">
                    @include('admin.shared.field', ['form' => $form, 'field' => DirectorySyncInput::NAME, 'name' => DirectorySyncInput::NAME, 'label' => 'Name', 'autocomplete' => 'off', 'value' => ''])
                    <div class="mb-3">
                        <label class="form-check">
                            <input class="form-check-input" type="checkbox" name="{{ DirectorySyncInput::PRIVATE }}" value="1" @checked($private)>
                            <span class="form-check-label">Private</span>
                        </label>
                    </div>
                </div>
            @endif
            @if (is_array($fixed))
                <input type="hidden" name="{{ DirectorySyncInput::FIXED }}" value="1">
                <input type="hidden" name="{{ MailingListInput::SET }}" value="{{ $fixed['set'] }}">
                @if ($fixed['field'] !== null)
                    <input type="hidden" name="{{ $fixed['field'] }}" value="{{ $fixed['recordId'] }}">
                @endif
                <p class="mb-3" data-testid="channelFixedPeople">People: {{ $fixed['words'] }}</p>
            @else
                <fieldset class="mb-3" data-testid="channelSets">
                    <legend class="form-label required">People</legend>
                    @if ($fixed instanceof ShownRefusal)
                        <div data-testid="channelFixedRefused"><x-refusal :refusal="$fixed" /></div>
                    @endif
                    @if ($sets instanceof ShownRefusal)
                        <x-refusal :refusal="$sets" />
                    @else
                        @foreach ($sets as $key => $set)
                            <label class="form-check">
                                <input @class(['form-check-input', 'is-invalid' => $setFault !== null]) type="radio" name="{{ MailingListInput::SET }}" value="{{ $key }}" @checked($chosenSet === $key)>
                                <span class="form-check-label">{{ MailingListWords::set($set) }}</span>
                            </label>
                        @endforeach
                        @if ($setFault !== null)
                            <div class="invalid-feedback d-block">{{ $setFault }}</div>
                        @endif
                    @endif
                </fieldset>
                @foreach ($records as $recordTypeValue => $choices)
                    @php
                        $recordType = PeopleSetRecordType::from($recordTypeValue);
                        $field = MailingListInput::recordField($recordType);
                        $fieldId = $form.'-'.$field;
                        $chosen = $typed ? (string) old($field, '') : '';
                        $fault = $recordFault !== null && in_array($chosenSet, $setsOf($recordType), true) ? $recordFault : null;
                    @endphp
                    <div class="mb-3" data-mh-shown-when="{{ MailingListInput::SET }}:{{ implode(' ', $setsOf($recordType)) }}" data-testid="channelRecord-{{ $recordTypeValue }}">
                        <label class="form-label" for="{{ $fieldId }}">{{ MailingListWords::recordLabel($recordType) }}</label>
                        @if ($choices instanceof ShownRefusal)
                            <select class="form-select" id="{{ $fieldId }}" disabled aria-describedby="{{ $fieldId }}-hint">
                                <option value="">{{ MailingListWords::cannotSee($recordType) }}</option>
                            </select>
                            <div class="form-hint" id="{{ $fieldId }}-hint">{{ MailingListWords::cannotSee($recordType) }}</div>
                        @else
                            <select @class(['form-select', 'is-invalid' => $fault !== null]) id="{{ $fieldId }}" name="{{ $field }}" @if ($fault !== null) aria-invalid="true" aria-describedby="{{ $fieldId }}-error" @endif>
                                <option value="">Choose one</option>
                                @foreach ($choices as $recordId => $words)
                                    <option value="{{ $recordId }}" @selected($chosen === (string) $recordId)>{{ $words }}</option>
                                @endforeach
                            </select>
                            @if ($fault !== null)
                                <div class="invalid-feedback" id="{{ $fieldId }}-error">{{ $fault }}</div>
                            @endif
                        @endif
                    </div>
                @endforeach
            @endif
            <p class="form-hint mb-0" data-testid="channelWithin">{{ DirectorySyncWords::WITHIN }}</p>
        </x-modal-page>
    @endif
</x-layouts.admin>
