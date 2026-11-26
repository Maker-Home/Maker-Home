{{--
    The form that adds a directory sync (App\Http\Controllers\Admin\DirectorySyncs\ShowDirectorySyncForm, SLK-4).
    Directory is one of $sets (listPeopleSets, by key, or its refusal), each a radio in the part's words
    (DirectorySyncWords::part()), with the record a part names chosen from $records (by the type of record:
    its records by id, or the refusal of their read, when the field is drawn disabled), as the mailing list
    form has them. Where its address fixes the part ($fixed, from DirectorySyncInput::fixed()), Directory is
    one line, "Course directory: Laser cutting", and the set and its record are hidden fields with the mark
    that the form was sent fixed; a fixed part the form would not offer is refused above the usual choices.
    Chat service is a radio for each of $services (the chat services that sync channels) where there are
    several, the first chosen until one is typed, or one line with the service as a hidden field where there is one. Channel is an existing
    channel, chosen in the select of the chosen service's channels not synced yet ($channels, by the
    service's plugin id), or a new one with its name and whether it is private; both are always offered.
    Where the chat services hold more channels than the API reads in one request, $channelsShown is the
    count it read, and the line under the selects says "Showing the first 2,000 channels." with it.
    It carries $idempotencyKey, the key its save sends. formFits.js shows only what the choices take: the
    record's select of the part chosen, the select of the service chosen, and the existing or the new
    channel's fields; with script off all of it shows. Where the read of the services or the channels was
    refused ($unread), the refusal is drawn with no form, and where no chat plugin that syncs channels is
    enabled ($noService) the sentence that says so. It is a form's own page (<x-modal-page>): the Directory
    sync page opens it in a modal, and it is a page of its own with script off.
--}}
@use('App\ApiClient\PeopleSetKey')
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
    $chosenChannel = $typed ? (string) old(DirectorySyncInput::CHANNEL, DirectorySyncInput::EXISTING) : DirectorySyncInput::EXISTING;
    $chosenPlugin = $typed ? (string) old(DirectorySyncInput::PLUGIN, '') : ($services[0]->pluginId ?? '');
    $placeFault = $faults->fieldFor($form, DirectorySyncInput::PLACE);
    $channelFault = $faults->fieldFor($form, DirectorySyncInput::CHANNEL);
    $pluginFault = $faults->fieldFor($form, DirectorySyncInput::PLUGIN);
    $private = $typed && old(DirectorySyncInput::PRIVATE) === '1';
    $chosenSet = $typed ? (string) old(MailingListInput::SET, '') : '';
    $setFault = $faults->fieldFor($form, MailingListInput::SET_FIELD);
    $recordFault = $faults->fieldFor($form, MailingListInput::RECORD_FIELD);
    $setsOf = static fn (PeopleSetRecordType $recordType): array => is_array($sets) ? array_keys(array_filter($sets, static fn (\App\ApiClient\MailingListPeopleSet $set): bool => $set->recordType === $recordType)) : [];
    $several = count($services) > 1;
    $within = is_array($fixed) && $fixed['set'] === PeopleSetKey::CompletedCourse->value ? DirectorySyncWords::WITHIN_COURSE : DirectorySyncWords::WITHIN;
@endphp
<x-layouts.admin :title="DirectorySyncWords::ADD" width="reading">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    @if ($unread !== null || $noService)
        <section class="mh-modal-page" data-mh-modal-body data-mh-modal-title="{{ DirectorySyncWords::ADD }}" data-mh-modal-title-id="directorySyncTitle" aria-labelledby="directorySyncTitle" data-testid="directorySyncsUnread">
            <header class="mh-modal__header">
                <h1 class="mh-modal__title" id="directorySyncTitle">{{ DirectorySyncWords::ADD }}</h1>
            </header>
            <div class="mh-modal__answer">
                @if ($unread !== null)
                    <x-refusal :refusal="$unread" />
                @else
                    <p class="mb-0" data-testid="noChatService">{{ DirectorySyncWords::NO_SERVICE }}</p>
                @endif
            </div>
            <footer class="mh-modal__actions">
                <a class="btn btn-outline-secondary" href="{{ route('admin.directorySyncs.index') }}" data-mh-modal-close>Close</a>
            </footer>
        </section>
    @else
        <x-modal-page :title="DirectorySyncWords::ADD" id="directorySync" testid="directorySyncForm" :save="DirectorySyncWords::SAVE"
                      :back="route('admin.directorySyncs.index')" :action="route('admin.directorySyncs.add')" :refusal="$faults->refusalFor($form)">
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
            @if (is_array($fixed))
                <input type="hidden" name="{{ DirectorySyncInput::FIXED }}" value="1">
                <input type="hidden" name="{{ MailingListInput::SET }}" value="{{ $fixed['set'] }}">
                @if ($fixed['field'] !== null)
                    <input type="hidden" name="{{ $fixed['field'] }}" value="{{ $fixed['recordId'] }}">
                @endif
                <p class="mb-3" data-testid="directorySyncFixedPart">{{ $fixed['words'] }}</p>
            @else
                <fieldset class="mb-3" data-testid="directorySyncParts">
                    <legend class="form-label required">Directory</legend>
                    @if ($fixed instanceof ShownRefusal)
                        <div data-testid="directorySyncFixedRefused"><x-refusal :refusal="$fixed" /></div>
                    @endif
                    @if ($sets instanceof ShownRefusal)
                        <x-refusal :refusal="$sets" />
                    @else
                        @foreach ($sets as $key => $set)
                            <label class="form-check">
                                <input @class(['form-check-input', 'is-invalid' => $setFault !== null]) type="radio" name="{{ MailingListInput::SET }}" value="{{ $key }}" @checked($chosenSet === $key)>
                                <span class="form-check-label">{{ DirectorySyncWords::part($key, $set) }}</span>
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
                    <div class="mb-3" data-mh-shown-when="{{ MailingListInput::SET }}:{{ implode(' ', $setsOf($recordType)) }}" data-testid="directorySyncRecord-{{ $recordTypeValue }}">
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
            @if ($several)
                <fieldset class="mb-3" data-testid="chatService">
                    <legend class="form-label required">Chat service</legend>
                    @foreach ($services as $service)
                        <label class="form-check">
                            <input @class(['form-check-input', 'is-invalid' => $pluginFault !== null]) type="radio" name="{{ DirectorySyncInput::PLUGIN }}" value="{{ $service->pluginId }}" @checked($chosenPlugin === $service->pluginId)>
                            <span class="form-check-label">{{ $service->name }}</span>
                        </label>
                    @endforeach
                    @if ($pluginFault !== null)
                        <div class="invalid-feedback d-block">{{ $pluginFault }}</div>
                    @endif
                </fieldset>
            @else
                <input type="hidden" name="{{ DirectorySyncInput::PLUGIN }}" value="{{ $services[0]->pluginId }}">
                <p class="mb-3" data-testid="chatService">Chat service: {{ $services[0]->name }}</p>
            @endif
            <fieldset class="mb-3" data-testid="channelChoice">
                <legend class="form-label required">Channel</legend>
                <label class="form-check">
                    <input class="form-check-input" type="radio" name="{{ DirectorySyncInput::CHANNEL }}" value="{{ DirectorySyncInput::EXISTING }}" @checked($chosenChannel === DirectorySyncInput::EXISTING)>
                    <span class="form-check-label">An existing channel</span>
                </label>
                <label class="form-check">
                    <input class="form-check-input" type="radio" name="{{ DirectorySyncInput::CHANNEL }}" value="{{ DirectorySyncInput::NEW }}" @checked($chosenChannel === DirectorySyncInput::NEW)>
                    <span class="form-check-label">A new channel</span>
                </label>
                @if ($channelFault !== null)
                    <div class="invalid-feedback d-block">{{ $channelFault }}</div>
                @endif
            </fieldset>
            <div data-mh-shown-when="{{ DirectorySyncInput::CHANNEL }}:{{ DirectorySyncInput::EXISTING }}">
                @foreach ($services as $service)
                    @php
                        $selectId = 'directorySync-place-'.$loop->index;
                        $chosenPlace = $typed ? (string) old(DirectorySyncInput::PLACE.'.'.$service->pluginId, '') : '';
                        $serviceChannels = $channels[$service->pluginId] ?? [];
                    @endphp
                    <div class="mb-3" @if ($several) data-mh-shown-when="{{ DirectorySyncInput::PLUGIN }}:{{ $service->pluginId }}" @endif data-testid="existingChannel">
                        <label class="form-label" for="{{ $selectId }}">Existing channel
                            @if ($several)<span class="visually-hidden">, {{ $service->name }}</span>@endif
                        </label>
                        <select @class(['form-select', 'is-invalid' => $placeFault !== null]) id="{{ $selectId }}" name="{{ DirectorySyncInput::placeField($service->pluginId) }}" @if ($placeFault !== null) aria-invalid="true" aria-describedby="{{ $selectId }}-error" @endif>
                            <option value="">{{ $serviceChannels === [] ? 'No channel to choose' : 'Choose one' }}</option>
                            @foreach ($serviceChannels as $channel)
                                <option value="{{ $channel->place }}" @selected($chosenPlace === $channel->place)>{{ $channel->name }}{{ $channel->private ? ', private' : '' }}</option>
                            @endforeach
                        </select>
                        @if ($placeFault !== null)
                            <div class="invalid-feedback" id="{{ $selectId }}-error">{{ $placeFault }}</div>
                        @endif
                    </div>
                @endforeach
                @if ($channelsShown !== null)
                    <div class="form-text" data-testid="channelsMore">Showing the first {{ number_format($channelsShown) }} channels.</div>
                @endif
            </div>
            <div data-mh-shown-when="{{ DirectorySyncInput::CHANNEL }}:{{ DirectorySyncInput::NEW }}" data-testid="newChannel">
                @include('admin.shared.field', ['form' => $form, 'field' => DirectorySyncInput::NAME, 'name' => DirectorySyncInput::NAME, 'label' => 'Name', 'autocomplete' => 'off', 'value' => ''])
                <div class="mb-3">
                    <label class="form-check">
                        <input class="form-check-input" type="checkbox" name="{{ DirectorySyncInput::PRIVATE }}" value="1" @checked($private)>
                        <span class="form-check-label">Private</span>
                    </label>
                </div>
            </div>
            <p class="form-hint mb-0" data-testid="directorySyncWithin">{{ $within }}</p>
        </x-modal-page>
    @endif
</x-layouts.admin>
