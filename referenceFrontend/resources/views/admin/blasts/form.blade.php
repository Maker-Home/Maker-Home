{{--
    The blast form (App\Http\Controllers\Admin\Blasts\ShowBlastForm, MSG-4, MSG-5). $blast is the blast
    changed, or null for a new one. It asks the name; Send by, a box for each channel; the subject and body
    an email carries; the text version a text and a chat channel carry, with the words texts end with as
    its hint; the mailing lists ($lists: each list in use, with its recipients, one still kept by the import
    drawn disabled; null where the lists cannot be read, when the field is drawn disabled and says so, and
    no list is sent); and for a chat channel, the rows of chat service and channel, as the notification page
    draws them ($transports: the message transports by name, or null where they are typed by id), shown by
    formFits.js only while Chat channel is ticked: the blast's channels, or one empty row where it has
    none, with Remove on each and "+ Add channel" under them (<x-repeater>, admin.blasts.placeRow). A list the blast goes to that the answer does not hold is
    drawn ticked by its name, so saving keeps it. A new one carries $idempotencyKey, so a second press makes
    no second blast. After a refusal what was typed is put back and each field the API names is marked. A
    form's own page (<x-modal-page>), which the list and the blast's page open in a modal. It is a
    full-width form: on a desktop the message stands on the left and whom it goes to on the right.
--}}
@use('App\ApiClient\BlastChannel')
@use('App\ApiClient\MailingListCharge')
@use('App\Http\Controllers\Admin\Blasts\BlastInput')
@use('App\Http\Controllers\Admin\Blasts\BlastWords')
@use('App\Http\Controllers\Admin\Blasts\SaveBlast')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = SaveBlast::FORM;
    $title = $blast === null ? 'New blast' : 'Edit '.$blast->name;
    $typed = $faults->form === $form;
    $channelValue = static fn (BlastChannel|string $channel): string => $channel instanceof BlastChannel ? $channel->value : $channel;
    $sentChannels = old('channels');
    $chosenChannels = $typed
        ? (is_array($sentChannels) ? array_keys(array_filter($sentChannels, static fn (mixed $ticked): bool => $ticked === '1')) : [])
        : array_map($channelValue, $blast?->channels ?? []);
    $sentLists = old('lists');
    $chosenLists = $typed
        ? (is_array($sentLists) ? array_values(array_filter($sentLists, is_string(...))) : [])
        : array_map(static fn (\App\ApiClient\MailingListSummary $list): string => $list->id, $blast?->lists ?? []);
    $listedIds = array_map(static fn (\App\ApiClient\MailingListView $list): string => $list->id, $lists ?? []);
    $notListed = array_values(array_filter($blast?->lists ?? [], static fn (\App\ApiClient\MailingListSummary $list): bool => ! in_array($list->id, $listedIds, true) && in_array($list->id, $chosenLists, true)));
    $channelsFault = $faults->fieldFor($form, 'channels');
    $listsFault = $faults->fieldFor($form, 'lists');
    $placesFault = $faults->fieldFor($form, 'sharedPlaces');
    $placeRows = [];
    foreach ($blast?->sharedPlaces ?? [] as $savedPlace) {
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
    <x-modal-page :title="$title" id="blastForm" testid="blastForm" save="Save" width="full" :method="$blast === null ? 'post' : 'patch'"
                  :back="$blast === null ? route('admin.blasts.index') : route('admin.blasts.show', ['blastId' => $blast->id])"
                  :action="$blast === null ? route('admin.blasts.store') : route('admin.blasts.change', ['blastId' => $blast->id])"
                  :refusal="$refusal" :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\Blasts\SaveBlast::FORM, $blast?->etag)">
        <x-slot:line>It is kept as a draft. Nothing is sent until you press Send on its page.</x-slot:line>
        @if ($idempotencyKey !== null)
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @endif
        <div data-testid="blastMessage">
            @include('admin.shared.field', ['form' => $form, 'field' => 'name', 'name' => 'name', 'label' => 'Name', 'required' => true, 'autocomplete' => 'off', 'value' => $blast?->name, 'testid' => 'blastName',
                'hint' => 'For the admins. Nobody it is sent to reads it.'])

            <fieldset class="mb-3" data-testid="sendBy">
                <legend class="form-label">Send by</legend>
                @foreach (BlastWords::CHANNELS as $value => $label)
                    <label class="form-check">
                        <input @class(['form-check-input', 'is-invalid' => $channelsFault !== null]) type="checkbox" name="channels[{{ $value }}]" value="1" @checked(in_array($value, $chosenChannels, true)) data-testid="channel-{{ $value }}">
                        <span class="form-check-label">{{ $label }}</span>
                    </label>
                @endforeach
                @if ($channelsFault !== null)
                    <div class="invalid-feedback d-block">{{ $channelsFault }}</div>
                @endif
            </fieldset>

            @include('admin.shared.field', ['form' => $form, 'field' => 'longVersion.subject', 'name' => 'longVersion[subject]', 'label' => 'Subject', 'autocomplete' => 'off', 'value' => $blast?->longVersion?->subject, 'testid' => 'blastSubject',
                'hint' => 'For email.'])
            @include('admin.shared.field', ['form' => $form, 'field' => 'longVersion.body', 'name' => 'longVersion[body]', 'label' => 'Body', 'type' => 'textarea', 'rows' => 10, 'value' => $blast?->longVersion?->body, 'testid' => 'blastBody',
                'hint' => 'The long version, for email. Plain text.'])
            @include('admin.shared.field', ['form' => $form, 'field' => 'shortVersion.body', 'name' => 'shortVersion[body]', 'label' => 'Text version', 'type' => 'textarea', 'rows' => 3, 'value' => $blast?->shortVersion?->body, 'testid' => 'blastText',
                'hint' => 'Texts end with Reply STOP to end texts.'])
        </div>

        <div data-testid="blastRecipients">
            <fieldset class="mb-3" data-testid="blastLists" @disabled($lists === null)>
                <legend class="form-label">Mailing lists</legend>
                @if ($lists === null)
                    <p class="form-hint mb-0" data-testid="listsNotShown">You can't see mailing lists.</p>
                @else
                    <input type="hidden" name="{{ BlastInput::LISTS_SHOWN }}" value="1">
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

            <fieldset class="mb-3" data-mh-shown-when="channels[chatChannel]:1" data-testid="blastPlaces">
                <legend class="form-label">Chat channels</legend>
                @if ($placesFault !== null)
                    <div class="invalid-feedback d-block">{{ $placesFault }}</div>
                @endif
                <x-repeater name="places" thing="channel" :rows="$placeRows" :blank="['pluginId' => '', 'place' => '']" row="admin.blasts.placeRow"
                            :with="['form' => $form, 'faults' => $faults, 'transports' => $transports]" />
            </fieldset>
        </div>
    </x-modal-page>
</x-layouts.admin>
