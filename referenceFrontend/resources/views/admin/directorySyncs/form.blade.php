{{--
    Add a directory sync (App\Http\Controllers\Admin\DirectorySyncs\ShowDirectorySyncForm, SLK-4, D317), a new
    record's page that is its form: the record head (<x-record-head>, the part #directorySyncNewHead) with Back
    alone ($steps: to the Directory sync page, or to the page it was opened from, as a course's), Sync where Save
    stands, and no More and no Discard; its button can be pressed from the start. Where the person may not
    add one ($saveWhyOff) the fields and Sync are drawn disabled with the kit's words. It is one section, so the head
    draws no links. Directory is one of $sets (listPeopleSets, by key, or its refusal), each a radio in the
    part's words (DirectorySyncWords::part()), with the record a part names chosen from $records (by the type of
    record: its records by id, or the refusal of their read, when the field is drawn disabled), as the mailing
    list's fields have them. Where its address fixes the part ($fixed, from DirectorySyncInput::fixed()),
    Directory is one line, "Course directory: Laser cutting", and the set and its record are hidden fields with
    the mark that the form was sent fixed; a fixed part the form would not offer is refused above the usual
    choices. Chat service is a radio for each of $services (the chat services that sync channels) where there
    are several, the first chosen until one is typed, or one line with the service as a hidden field where
    there is one. Channel is an existing channel, chosen in the select of the chosen service's channels not
    synced yet ($channels, by the service's plugin id), or a new one with its name and whether it is private;
    both are always offered. Where the chat services hold more channels than the API reads in one request,
    $channelsShown is the count it read, and the line under the selects says "Showing the first 2,000
    channels." with it. formFits.js shows only what the choices take: the record's select of the part chosen,
    the select of the service chosen, and the existing or the new channel's fields; with script off all of it
    shows.

    The form (#directorySyncNewForm) is sent as a page (data-mh-page) to the page's own address, its query (the
    fixed part and where it was opened from, $query) kept, so the dialog that confirms it is the person is
    drawn over this page, and carries where it was opened from among its fields too, so the form sent again
    after the dialog keeps it. It carries $idempotencyKey, the key its save sends. Where the read of the services
    or the channels was refused ($unread), the head has no Sync and the refusal is drawn with no form, and
    where no chat plugin that syncs channels is enabled ($noService) the sentence that says so.
--}}
@use('App\ApiClient\PeopleSetKey')
@use('App\ApiClient\PeopleSetRecordType')
@use('App\Http\Controllers\Admin\DirectorySyncs\AddDirectorySync')
@use('App\Http\Controllers\Admin\DirectorySyncs\DirectorySyncInput')
@use('App\Http\Controllers\Admin\DirectorySyncs\ShowDirectorySyncForm')
@use('App\Http\Controllers\Admin\MailingLists\MailingListInput')
@use('App\Support\Admin\DirectorySyncWords')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\Lists\ListAddress')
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
<x-layouts.admin :title="DirectorySyncWords::ADD">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    @if ($unread !== null || $noService)
        <x-record-head :title="DirectorySyncWords::ADD" :steps="$steps" part="directorySyncNewHead" />
        <div class="mh-record">
            <x-record-section id="directorySyncNewSection" :title="DirectorySyncWords::TITLE" card testid="directorySyncsUnread">
                @if ($unread !== null)
                    <x-refusal :refusal="$unread" />
                @else
                    <p class="mb-0" data-testid="noChatService">{{ DirectorySyncWords::NO_SERVICE }}</p>
                @endif
            </x-record-section>
        </div>
    @else
        <x-record-head :title="DirectorySyncWords::ADD" :steps="$steps" :form="ShowDirectorySyncForm::FORM_ID" :save="DirectorySyncWords::SAVE" :save-why-off="$saveWhyOff" part="directorySyncNewHead" :changed="$faults->form === $form" />
        <div class="mh-record">
            <form id="{{ ShowDirectorySyncForm::FORM_ID }}" class="mh-record__form" method="post" action="{{ route('admin.directorySyncs.add', $query) }}" data-mh-page data-testid="directorySyncForm">
                @csrf
                <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
                @isset($query[ListAddress::FIELD])
                    <input type="hidden" name="{{ ListAddress::FIELD }}" value="{{ $query[ListAddress::FIELD] }}">
                @endisset
                @if ($faults->refusalFor($form) !== null)
                    <div class="mh-record__refusal" data-testid="directorySyncRefused"><x-refusal :refusal="$faults->refusalFor($form)" /></div>
                @endif
                <fieldset @disabled($saveWhyOff !== null) class="mh-record__fields">
                <x-record-section id="directorySyncNewSection" :title="DirectorySyncWords::TITLE" card testid="sectionDirectorySync">
                    @if ($saveWhyOff !== null)
                        <div class="form-hint mb-3" data-testid="directorySyncNoPermission">{{ $saveWhyOff }}</div>
                    @endif
                    @if (is_array($fixed))
                        <input type="hidden" name="{{ DirectorySyncInput::FIXED }}" value="1">
                        <input type="hidden" name="{{ MailingListInput::SET }}" value="{{ $fixed['set'] }}">
                        @if ($fixed['field'] !== null)
                            <input type="hidden" name="{{ $fixed['field'] }}" value="{{ $fixed['recordId'] }}">
                        @endif
                        <p class="mb-3" data-testid="directorySyncFixedPart">{{ $fixed['words'] }}</p>
                    @else
                        @if ($fixed instanceof ShownRefusal)
                            <div data-testid="directorySyncFixedRefused"><x-refusal :refusal="$fixed" /></div>
                        @endif
                        @if ($sets instanceof ShownRefusal)
                            <fieldset class="mb-3" data-testid="directorySyncParts">
                                <legend class="form-label required">Directory</legend>
                                <x-refusal :refusal="$sets" />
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
                                $chosen = $typed ? (string) old($field, '') : '';
                                $fault = $recordFault !== null && in_array($chosenSet, $setsOf($recordType), true) ? $recordFault : null;
                            @endphp
                            <div data-mh-shown-when="{{ MailingListInput::SET }}:{{ implode(' ', $setsOf($recordType)) }}" data-testid="directorySyncRecord-{{ $recordTypeValue }}">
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
                    @endif
                    @if ($several)
                        <x-choices class="mb-3" data-testid="chatService" :name="DirectorySyncInput::PLUGIN" :id="$form.'-plugin'" label="Chat service" required stacked :hide-label="false"
                                   :choices="array_column($services, 'name', 'pluginId')" :value="$chosenPlugin" :error="$pluginFault" />
                    @else
                        <input type="hidden" name="{{ DirectorySyncInput::PLUGIN }}" value="{{ $services[0]->pluginId }}">
                        <p class="mb-3" data-testid="chatService">Chat service: {{ $services[0]->name }}</p>
                    @endif
                    <x-choices class="mb-3" data-testid="channelChoice" :name="DirectorySyncInput::CHANNEL" :id="$form.'-channel'" label="Channel" required stacked :hide-label="false"
                               :choices="[DirectorySyncInput::EXISTING => 'An existing channel', DirectorySyncInput::NEW => 'A new channel']" :value="$chosenChannel" :error="$channelFault" />
                    <div data-mh-shown-when="{{ DirectorySyncInput::CHANNEL }}:{{ DirectorySyncInput::EXISTING }}">
                        @foreach ($services as $service)
                            @php
                                $selectId = 'directorySync-place-'.$loop->index;
                                $chosenPlace = $typed ? (string) old(DirectorySyncInput::PLACE.'.'.$service->pluginId, '') : '';
                                $serviceChannels = $channels[$service->pluginId] ?? [];
                            @endphp
                            <div @if ($several) data-mh-shown-when="{{ DirectorySyncInput::PLUGIN }}:{{ $service->pluginId }}" @endif data-testid="existingChannel">
                                <x-field field="place" :name="DirectorySyncInput::placeField($service->pluginId)" :id="$selectId" :label="'Existing channel'.($several ? ', '.$service->name : '')" type="select" :error="$placeFault">
                                    <option value="">{{ $serviceChannels === [] ? 'No channel to choose' : 'Choose one' }}</option>
                                    @foreach ($serviceChannels as $channel)
                                        <option value="{{ $channel->place }}" @selected($chosenPlace === $channel->place)>{{ $channel->name }}{{ $channel->private ? ', private' : '' }}</option>
                                    @endforeach
                                </x-field>
                            </div>
                        @endforeach
                        @if ($channelsShown !== null)
                            <div class="form-text" data-testid="channelsMore">Showing the first {{ number_format($channelsShown) }} channels.</div>
                        @endif
                    </div>
                    <div data-mh-shown-when="{{ DirectorySyncInput::CHANNEL }}:{{ DirectorySyncInput::NEW }}" data-testid="newChannel">
                        <x-field :form="$form" :faults="$faults" :field="DirectorySyncInput::NAME" :name="DirectorySyncInput::NAME" label="Name" value="" autocomplete="off" />
                        <x-field field="private" :name="DirectorySyncInput::PRIVATE" :id="$form.'-private'" label="Private" type="checkbox" value="1" :checked="$private" />
                    </div>
                    <p class="form-hint mb-0" data-testid="directorySyncWithin">{{ $within }}</p>
                </x-record-section>
                </fieldset>
            </form>
        </div>
    @endif
</x-layouts.admin>
