{{--
    The broadcast form (App\Http\Controllers\Admin\Broadcasts\ShowBroadcastForm, MSG-4, MSG-5). $broadcast is the broadcast
    changed, or null for a new one. It asks the name; Send by, a box for each channel; the subject and body
    an email carries; the text version a text and a chat channel carry, with the words texts end with as
    its hint; the mailing lists ($lists: each list in use, with its recipients, one still kept by the import
    drawn disabled; null where the lists cannot be read, when the field is drawn disabled and says so, and
    no list is sent); and for a chat channel, the rows of chat service and channel, as the notification page
    draws them ($transports: the message transports by name, or null where they are typed by id), shown by
    formFits.js only while Chat channel is ticked: the broadcast's channels, or one empty row where it has
    none, with Remove on each and "+ Add channel" under them (<x-repeater>, admin.broadcasts.placeRow). A list the broadcast goes to that the answer does not hold is
    drawn ticked by its name, so saving keeps it. A new one carries $idempotencyKey, so a second press makes
    no second broadcast. After a refusal what was typed is put back and each field the API names is marked. A
    form's own page (<x-modal-page>), which the list and the broadcast's page open in a modal. It is a
    full-width form: on a desktop the message stands on the left and whom it goes to on the right.
--}}
@use('App\ApiClient\BroadcastChannel')
@use('App\ApiClient\MailingListCharge')
@use('App\Http\Controllers\Admin\Broadcasts\BroadcastInput')
@use('App\Http\Controllers\Admin\Broadcasts\BroadcastWords')
@use('App\Http\Controllers\Admin\Broadcasts\SaveBroadcast')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = SaveBroadcast::FORM;
    $title = $broadcast === null ? 'New broadcast' : 'Edit '.$broadcast->name;
    $typed = $faults->form === $form;
    $channelValue = static fn (BroadcastChannel|string $channel): string => $channel instanceof BroadcastChannel ? $channel->value : $channel;
    $sentChannels = old('channels');
    $chosenChannels = $typed
        ? (is_array($sentChannels) ? array_keys(array_filter($sentChannels, static fn (mixed $ticked): bool => $ticked === '1')) : [])
        : array_map($channelValue, $broadcast?->channels ?? []);
    $sentLists = old('lists');
    $chosenLists = $typed
        ? (is_array($sentLists) ? array_values(array_filter($sentLists, is_string(...))) : [])
        : array_map(static fn (\App\ApiClient\MailingListSummary $list): string => $list->id, $broadcast?->lists ?? []);
    $listedIds = array_map(static fn (\App\ApiClient\MailingListView $list): string => $list->id, $lists ?? []);
    $notListed = array_values(array_filter($broadcast?->lists ?? [], static fn (\App\ApiClient\MailingListSummary $list): bool => ! in_array($list->id, $listedIds, true) && in_array($list->id, $chosenLists, true)));
    $channelsFault = $faults->fieldFor($form, 'channels');
    $listsFault = $faults->fieldFor($form, 'lists');
    $placesFault = $faults->fieldFor($form, 'sharedPlaces');
    $placeRows = [];
    foreach ($broadcast?->sharedPlaces ?? [] as $savedPlace) {
        $placeRows[] = ['pluginId' => $savedPlace->pluginId, 'place' => $savedPlace->place];
    }
    if ($typed) {
        $placeRows = [];
        foreach ((array) old('places', []) as $at => $sentRow) {
            $sentRow = is_array($sentRow) ? $sentRow : [];
            $placeRows[(int) $at] = ['pluginId' => is_string($sentRow['pluginId'] ?? null) ? $sentRow['pluginId'] : '', 'place' => is_string($sentRow['place'] ?? null) ? $sentRow['place'] : ''];
        }
    }
    $refusal = $faults->refusalFor($form);
@endphp
<x-layouts.admin :title="$title" width="full">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page :title="$title" id="broadcastForm" testid="broadcastForm" save="Save" width="full" :method="$broadcast === null ? 'post' : 'patch'"
                  :back="$broadcast === null ? route('admin.broadcasts.index') : route('admin.broadcasts.show', ['broadcastId' => $broadcast->id])"
                  :action="$broadcast === null ? route('admin.broadcasts.store') : route('admin.broadcasts.change', ['broadcastId' => $broadcast->id])"
                  :refusal="$refusal" :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\Broadcasts\SaveBroadcast::FORM, $broadcast?->etag)">
        <x-slot:line>It is kept as a draft. Nothing is sent until you press Send on its page.</x-slot:line>
        @if ($idempotencyKey !== null)
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @endif
        <div data-testid="broadcastMessage">
            @include('admin.shared.field', ['form' => $form, 'field' => 'name', 'name' => 'name', 'label' => 'Name', 'required' => true, 'autocomplete' => 'off', 'value' => $broadcast?->name, 'testid' => 'broadcastName',
                'hint' => 'For the admins. Nobody it is sent to reads it.'])

            <fieldset class="mb-3" data-testid="sendBy">
                <legend class="form-label">Send by</legend>
                @foreach (BroadcastWords::CHANNELS as $value => $label)
                    <label class="form-check">
                        <input @class(['form-check-input', 'is-invalid' => $channelsFault !== null]) type="checkbox" name="channels[{{ $value }}]" value="1" @checked(in_array($value, $chosenChannels, true)) data-testid="channel-{{ $value }}">
                        <span class="form-check-label">{{ $label }}</span>
                    </label>
                @endforeach
                @if ($channelsFault !== null)
                    <div class="invalid-feedback d-block">{{ $channelsFault }}</div>
                @endif
            </fieldset>

            @include('admin.shared.field', ['form' => $form, 'field' => 'longVersion.subject', 'name' => 'longVersion[subject]', 'label' => 'Subject', 'autocomplete' => 'off', 'value' => $broadcast?->longVersion?->subject, 'testid' => 'broadcastSubject',
                'hint' => 'For email.'])
            @include('admin.shared.field', ['form' => $form, 'field' => 'longVersion.body', 'name' => 'longVersion[body]', 'label' => 'Body', 'type' => 'textarea', 'rows' => 10, 'value' => $broadcast?->longVersion?->body, 'testid' => 'broadcastBody',
                'hint' => 'The long version, for email. Plain text.'])
            @include('admin.shared.field', ['form' => $form, 'field' => 'shortVersion.body', 'name' => 'shortVersion[body]', 'label' => 'Text version', 'type' => 'textarea', 'rows' => 3, 'value' => $broadcast?->shortVersion?->body, 'testid' => 'broadcastText',
                'hint' => 'Texts end with Reply STOP to end texts.'])
        </div>

        <div data-testid="broadcastRecipients">
            <fieldset class="mb-3" data-testid="broadcastLists" @disabled($lists === null)>
                <legend class="form-label">Mailing lists</legend>
                @if ($lists === null)
                    <p class="form-hint mb-0" data-testid="listsNotShown">You can't see mailing lists.</p>
                @else
                    <input type="hidden" name="{{ BroadcastInput::LISTS_SHOWN }}" value="1">
                    @if ($lists === [] && $notListed === [])
                        <p class="form-hint mb-0" data-testid="noLists">No mailing list is in use yet.</p>
                    @endif
                    @foreach ($lists as $list)
                        @php
                            $fromImport = $list->inCharge === MailingListCharge::Source;
                            $ticked = in_array($list->id, $chosenLists, true);
                        @endphp
                        <label class="form-check">
                            <input @class(['form-check-input', 'is-invalid' => $listsFault !== null]) type="checkbox" name="lists[]" value="{{ $list->id }}" @checked($ticked) @disabled($fromImport) data-testid="list">
                            <span class="form-check-label">{{ $list->name }} <span class="text-secondary">{{ number_format($list->size ?? 0) }} {{ $list->size === 1 ? 'recipient' : 'recipients' }}</span>
                                @if ($fromImport)
                                    <span class="text-secondary" data-testid="listFromImport">Managed by the import</span>
                                @endif
                            </span>
                        </label>
                        @if ($fromImport && $ticked)
                            <input type="hidden" name="lists[]" value="{{ $list->id }}">
                        @endif
                    @endforeach
                    @foreach ($notListed as $list)
                        <label class="form-check">
                            <input class="form-check-input" type="checkbox" name="lists[]" value="{{ $list->id }}" checked data-testid="list">
                            <span class="form-check-label">{{ $list->name }}</span>
                        </label>
                    @endforeach
                    @if ($listsFault !== null)
                        <div class="invalid-feedback d-block">{{ $listsFault }}</div>
                    @endif
                @endif
            </fieldset>

            <fieldset class="mb-3" data-mh-shown-when="channels[chatChannel]:1" data-testid="broadcastPlaces">
                <legend class="form-label">Chat channels</legend>
                @if ($placesFault !== null)
                    <div class="invalid-feedback d-block">{{ $placesFault }}</div>
                @endif
                <x-repeater name="places" thing="channel" :rows="$placeRows" :blank="['pluginId' => '', 'place' => '']" row="admin.broadcasts.placeRow"
                            :with="['form' => $form, 'faults' => $faults, 'transports' => $transports]" />
            </fieldset>
        </div>
    </x-modal-page>
</x-layouts.admin>
