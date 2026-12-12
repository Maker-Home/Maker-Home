{{--
    A broadcast's own fields (MSG-4, MSG-5), drawn inside a form as two sections: a draft's page
    (admin.broadcasts.show) and New broadcast (admin.broadcasts.new). $broadcast is the broadcast as read, or null
    for a new one; $form the form's name, which its refusal names.

    Message (#broadcastMessageSection): the name; Send by, a box for each channel; the subject and body an email
    carries; the text version a text and a chat channel carry, with the words texts end with as its hint.

    Send to (#broadcastSendToSection): the mailing lists ($lists: each list in use, with its recipients, one still
    kept by the import drawn disabled and kept by a hidden field; a list the broadcast goes to that the answer
    does not hold drawn ticked by its name, so saving keeps it). Where $lists is null, the lists were not read:
    the broadcast's own lists are drawn ticked and disabled, with "You can't see mailing lists." where the
    fields are open ($fieldsOpen), and no list is sent, so a save leaves them as they are. Then, for a chat
    channel, the rows of chat service and channel ($transports: the message transports by name, or null where
    they are typed by id), shown only while Chat channel is ticked (<x-fits>): the broadcast's channels, or
    one empty row where it has none, with Remove on each and "+ Add channel" under them (<x-repeater>,
    admin.broadcasts.destinationRow); not once its send has started ($started), since Results lists each chat channel
    with its state. After a refusal what was typed is put back and each field the API names is
    marked, a chat channel's on its row.
--}}
@use('App\ApiClient\BroadcastChannel')
@use('App\ApiClient\MailingListCharge')
@use('App\Http\Controllers\Admin\Broadcasts\BroadcastInput')
@use('App\Http\Controllers\Admin\Broadcasts\BroadcastWords')
@php
    $typed = $faults->form === $form;
    $channelValue = static fn (BroadcastChannel|string $channel): string => $channel instanceof BroadcastChannel ? $channel->value : $channel;
    $sentChannels = old('channels');
    $chosenChannels = $typed
        ? (is_array($sentChannels) ? array_keys(array_filter($sentChannels, static fn (mixed $ticked): bool => $ticked === '1')) : [])
        : array_map($channelValue, $broadcast?->channels ?? []);
    $sentLists = old('lists');
    $chosenLists = $typed
        ? (is_array($sentLists) ? array_values(array_filter($sentLists, is_string(...))) : [])
        : array_map(static fn (\App\ApiClient\Reference $list): string => $list->id, $broadcast?->lists ?? []);
    $listedIds = array_map(static fn (\App\ApiClient\MailingListView $list): string => $list->id, $lists ?? []);
    $notListed = array_values(array_filter($broadcast?->lists ?? [], static fn (\App\ApiClient\Reference $list): bool => ! in_array($list->id, $listedIds, true) && ($lists === null || in_array($list->id, $chosenLists, true))));
    $channelsFault = $faults->fieldFor($form, 'channels');
    $listsFault = $faults->fieldFor($form, 'lists');
    $placesFault = $faults->fieldFor($form, 'destinations');
    $destinationRows = [];
    foreach ($broadcast?->destinations ?? [] as $savedPlace) {
        $destinationRows[] = ['pluginId' => $savedPlace->pluginId, 'destination' => $savedPlace->destination];
    }
    if ($typed) {
        $destinationRows = [];
        foreach ((array) old('destinations', []) as $at => $sentRow) {
            $sentRow = is_array($sentRow) ? $sentRow : [];
            $destinationRows[(int) $at] = ['pluginId' => is_string($sentRow['pluginId'] ?? null) ? $sentRow['pluginId'] : '', 'destination' => is_string($sentRow['destination'] ?? null) ? $sentRow['destination'] : ''];
        }
    }
@endphp
<x-record-section id="broadcastMessageSection" title="Message" card testid="broadcastMessage">
    <x-field :form="$form" :faults="$faults" field="name" label="Name" width="long" :value="$broadcast?->name" :required="$fieldsOpen" hint="For the admins. Nobody it is sent to reads it." autocomplete="off" testid="broadcastName" />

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

    <x-field :form="$form" :faults="$faults" field="longVersion.subject" label="Subject" width="long" :value="$broadcast?->longVersion?->subject" hint="For email." autocomplete="off" testid="broadcastSubject" />
    <x-field :form="$form" :faults="$faults" field="longVersion.body" label="Body" type="textarea" :value="$broadcast?->longVersion?->body" hint="The long version, for email. Plain text." rows="10" testid="broadcastBody" />
    <x-field :form="$form" :faults="$faults" field="shortVersion.body" label="Text version" type="textarea" :value="$broadcast?->shortVersion?->body" hint="Texts end with Reply STOP to end texts." rows="3" testid="broadcastText" />
</x-record-section>

<x-record-section id="broadcastSendToSection" title="Send to" card testid="broadcastRecipients">
    <fieldset class="mb-3" data-testid="broadcastLists" @disabled($lists === null)>
        <legend class="form-label">Mailing lists</legend>
        @if ($lists === null && $fieldsOpen)
            <p class="form-hint" data-testid="listsNotShown">You can't see mailing lists.</p>
        @endif
        @if ($lists !== null)
            <input type="hidden" name="{{ BroadcastInput::LISTS_SHOWN }}" value="1">
        @endif
        @if (($lists ?? []) === [] && $notListed === [])
            <p class="form-hint mb-0" data-testid="noLists">{{ $lists === null ? 'None yet.' : 'No mailing list is in use yet.' }}</p>
        @endif
        @foreach ($lists ?? [] as $list)
            @php
                $fromImport = $list->inCharge === MailingListCharge::Source;
                $ticked = in_array($list->id, $chosenLists, true);
            @endphp
            <label class="form-check">
                <input @class(['form-check-input', 'is-invalid' => $listsFault !== null]) type="checkbox" name="lists[]" value="{{ $list->id }}" @checked($ticked) @disabled($fromImport) data-testid="list">
                <span class="form-check-label">{{ $list->name }} <span class="text-secondary">{{ \App\Support\Admin\SystemWords::count($list->size ?? 0, 'recipient', 'recipients') }}</span>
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
    </fieldset>

    @unless ($started)
        <x-fits as="fieldset" class="mb-0" when="channels[chatChannel]:1" :current="in_array('chatChannel', $chosenChannels, true) ? '1' : ''" data-testid="broadcastPlaces">
            <legend class="form-label">Chat channels</legend>
            @if ($placesFault !== null)
                <div class="invalid-feedback d-block">{{ $placesFault }}</div>
            @endif
            <x-repeater name="destinations" thing="channel" :rows="$destinationRows" :blank="['pluginId' => '', 'destination' => '']" row="admin.broadcasts.destinationRow"
                        :with="['form' => $form, 'faults' => $faults, 'transports' => $transports]" />
        </x-fits>
    @endunless
</x-record-section>
