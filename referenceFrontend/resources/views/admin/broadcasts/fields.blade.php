{{--
    A broadcast's own fields, drawn inside a form as the sections Message and Send to (MSG-4, MSG-5). $broadcast
    is the broadcast as read, or null for a new one, and $broadcastLists every mailing list it goes to; $form the form's name, which its refusal names; $lists the
    mailing lists in use, each with its recipients, or null where they were not read, when the broadcast's own
    lists are drawn with no remove marks, the add control disabled and no list sent, so a save leaves them;
    $transports the chat services by name, or null where they are typed by id; $started whether the send has
    started, after which the chat channels are no field. A list the import keeps is marked Managed by the import
    and is sent as it stands. After a refusal what was typed is put back and each field the API names is marked,
    a chat channel's on its row.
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
    $listed = [];
    foreach ($lists ?? [] as $list) {
        $listed[$list->id] = $list;
    }
    $chosenLists = [];
    foreach ($broadcastLists ?? [] as $list) {
        $known = $listed[$list->id] ?? null;
        $fromImport = $known !== null && $known->inCharge === MailingListCharge::Source;
        $chosenLists[] = [
            'id' => $list->id,
            'name' => $list->name,
            'type' => $fromImport ? 'Managed by the import' : ($known === null ? null : \App\Http\Controllers\Admin\Picks\SearchMailingLists::recipients($known)),
            'fixed' => $fromImport,
        ];
    }
    $listsHint = $lists === [] && $chosenLists === [] ? 'No mailing list is in use yet.' : null;
    $channelsFault = $faults->fieldFor($form, 'channels');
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
    @if ($lists !== null)
        <input type="hidden" name="{{ BroadcastInput::LISTS_SHOWN }}" value="1">
    @endif
    <x-pills-field :form="$form" :faults="$faults" field="lists" name="lists" label="Mailing lists" :chosen="$chosenLists"
                   :search="route('admin.picks.mailingLists')" add-label="+ Add a mailing list" :hint="$listsHint"
                   :no-permission="$lists === null" testid="broadcastLists" />

    @unless ($started)
        <x-fits as="fieldset" class="mb-0" when="channels[chatChannel]:1" :current="in_array('chatChannel', $chosenChannels, true) ? '1' : ''" data-testid="broadcastPlaces">
            <legend class="form-label">Chat channels</legend>
            @if ($placesFault !== null)
                <div class="invalid-feedback d-block">{{ $placesFault }}</div>
            @endif
            <x-repeater name="destinations" thing="channel" :rows="$destinationRows" :blank="['pluginId' => '', 'destination' => '']" row="admin.broadcasts.destinationRow"
                        :columns="['Chat service' => 'text', 'Channel' => 'text']"
                        :with="['form' => $form, 'faults' => $faults, 'transports' => $transports]" />
        </x-fits>
    @endunless
</x-record-section>
