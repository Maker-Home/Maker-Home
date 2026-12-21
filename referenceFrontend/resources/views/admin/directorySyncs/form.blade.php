{{--
    Add a directory sync (App\Http\Controllers\Admin\DirectorySyncs\ShowDirectorySyncForm, SLK-4, D317), a new
    record's page that is its form: the record head (<x-record-head>, the part #directorySyncNewHead) with Back
    alone ($steps: to the Directory sync page, or to the page it was opened from, as a program's), Sync where Save
    stands, and no More and no Discard; its button can be pressed from the start. Where the person may not
    add one ($saveWhyOff) the fields and Sync are drawn disabled with the kit's words. It is one section, so the head
    draws no links. Directory is admin.directorySyncs.fields: one of $sets with the record a part names chosen
    from $records, what was typed put back after a refusal. Where its address fixes the part ($fixed, from DirectorySyncInput::fixed()),
    Directory is one line, "Program directory: Laser cutting", and the set and its record are hidden fields with
    the mark that the form was sent fixed; a fixed part the form would not offer is refused above the usual
    choices. Fixed to a program ($fixed['program'], DirectorySyncInput::programChoices()), Directory is a radio
    for each of the program's directories, its completers chosen until one is typed, then the holders of each
    certification it grants, each with its hint; where it grants none, the holders' choice is drawn disabled
    with why, and the program's id is a hidden field. Chat service is a radio for each of $services (the chat services that sync channels) where there
    are several, the first chosen until one is typed, or one line with the service as a hidden field where
    there is one. Channel is an existing channel, chosen in the select of the chosen service's channels not
    synced yet ($channels, by the service's plugin id), or a new one with its name and whether it is private;
    both are always offered. Where the chat services hold more channels than the API reads in one request,
    $channelsShown is the count it read, and the line under the selects says "Showing the first 2,000
    channels." with it. Only what the choices take stands (<x-fits>): the record's select of the part chosen,
    the select of the service chosen, and the existing or the new channel's fields.

    The form (#directorySyncNewForm) is sent as a page (data-mh-page) to the page's own address, its query (the
    fixed part and where it was opened from, $query) kept, so the dialog that confirms it is the person is
    drawn over this page, and carries where it was opened from among its fields too, so the form sent again
    after the dialog keeps it. It carries $idempotencyKey, the key its save sends. Where the read of the services
    or the channels was refused ($unread), the head has no Sync and the refusal is drawn with no form, and
    where no chat plugin that syncs channels is enabled ($noService) the sentence that says so.
--}}
@use('App\ApiClient\PeopleSetRecordType')
@use('App\Http\Controllers\Admin\DirectorySyncs\AddDirectorySync')
@use('App\Http\Controllers\Admin\DirectorySyncs\DirectorySyncInput')
@use('App\Http\Controllers\Admin\DirectorySyncs\ShowDirectorySyncForm')
@use('App\Http\Controllers\Admin\MailingLists\MailingListInput')
@use('App\Support\Admin\DirectorySyncWords')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\Lists\ListUrl')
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
    $chosenRecords = $typed ? collect(PeopleSetRecordType::cases())->mapWithKeys(static fn (PeopleSetRecordType $type): array => [MailingListInput::recordField($type) => (string) old(MailingListInput::recordField($type), '')])->all() : [];
    $several = count($services) > 1;
    $within = is_array($fixed) && $fixed['program'] !== null ? DirectorySyncWords::WITHIN_SOON : DirectorySyncWords::WITHIN;
    $chosenDirectory = $typed ? (string) old(DirectorySyncInput::PROGRAM_DIRECTORY, DirectorySyncInput::COMPLETERS) : DirectorySyncInput::COMPLETERS;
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
                @isset($query[ListUrl::FIELD])
                    <input type="hidden" name="{{ ListUrl::FIELD }}" value="{{ $query[ListUrl::FIELD] }}">
                @endisset
                @if ($faults->refusalFor($form) !== null)
                    <div class="mh-record__refusal" data-testid="directorySyncRefused"><x-refusal :refusal="$faults->refusalFor($form)" /></div>
                @endif
                <fieldset @disabled($saveWhyOff !== null) class="mh-record__fields">
                <x-record-section id="directorySyncNewSection" :title="DirectorySyncWords::TITLE" card testid="sectionDirectorySync">
                    @if ($saveWhyOff !== null)
                        <div class="form-hint mb-3" data-testid="directorySyncNoPermission">{{ $saveWhyOff }}</div>
                    @endif
                    @if (is_array($fixed) && $fixed['program'] !== null)
                        <input type="hidden" name="{{ DirectorySyncInput::FIXED }}" value="1">
                        <input type="hidden" name="{{ $fixed['field'] }}" value="{{ $fixed['recordId'] }}">
                        <x-choices class="mb-3" data-testid="directorySyncProgramDirectory" :name="DirectorySyncInput::PROGRAM_DIRECTORY" :id="$form.'-programDirectory'" label="Directory" required stacked :hide-label="false"
                                   :choices="$fixed['program']['choices']" :disabled-choices="$fixed['program']['disabled']" :hints="$fixed['program']['hints']" :value="$chosenDirectory"
                                   :error="$faults->fieldFor($form, MailingListInput::SET_FIELD) ?? $faults->fieldFor($form, MailingListInput::RECORD_FIELD)" testid="programDirectory" />
                    @elseif (is_array($fixed))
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
                        @include('admin.directorySyncs.fields', ['form' => $form, 'sets' => $sets, 'records' => $records, 'chosenSet' => $chosenSet, 'chosenRecords' => $chosenRecords])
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
                    <x-fits :when="DirectorySyncInput::CHANNEL.':'.DirectorySyncInput::EXISTING" :current="$chosenChannel === '' ? null : $chosenChannel">
                        @foreach ($services as $service)
                            @php
                                $selectId = 'directorySync-channel-'.$loop->index;
                                $chosenPlace = $typed ? (string) old(DirectorySyncInput::PLACE.'.'.$service->pluginId, '') : '';
                                $serviceChannels = $channels[$service->pluginId] ?? [];
                            @endphp
                            <x-fits :when="$several ? DirectorySyncInput::PLUGIN.':'.$service->pluginId : null" :current="$chosenPlugin === '' ? null : $chosenPlugin" data-testid="existingChannel">
                                <x-field field="channelId" :name="DirectorySyncInput::channelIdField($service->pluginId)" :id="$selectId" :label="'Existing channel'.($several ? ', '.$service->name : '')" type="select" :error="$placeFault">
                                    <option value="">{{ $serviceChannels === [] ? 'No channel to choose' : 'Choose one' }}</option>
                                    @foreach ($serviceChannels as $channel)
                                        <option value="{{ $channel->channelId }}" @selected($chosenPlace === $channel->channelId)>{{ $channel->name }}{{ $channel->private ? ', private' : '' }}</option>
                                    @endforeach
                                </x-field>
                            </x-fits>
                        @endforeach
                        @if ($channelsShown !== null)
                            <div class="form-text" data-testid="channelsMore">Showing the first {{ \App\Support\Admin\SystemWords::number($channelsShown) }} channels.</div>
                        @endif
                    </x-fits>
                    <x-fits :when="DirectorySyncInput::CHANNEL.':'.DirectorySyncInput::NEW" :current="$chosenChannel === '' ? null : $chosenChannel" data-testid="newChannel">
                        <x-field :form="$form" :faults="$faults" :field="DirectorySyncInput::NAME" :name="DirectorySyncInput::NAME" label="Name" width="long" value="" autocomplete="off" />
                        <x-field field="private" :name="DirectorySyncInput::PRIVATE" :id="$form.'-private'" label="Private" type="checkbox" value="1" :checked="$private" />
                    </x-fits>
                    <p class="form-hint mb-0" data-testid="directorySyncWithin">{{ $within }}</p>
                </x-record-section>
                </fieldset>
            </form>
        </div>
    @endif
</x-layouts.admin>
