{{--
    The blast form (App\Http\Controllers\Admin\Blasts\ShowBlastForm, MSG-4, MSG-5). $blast is the blast
    changed, or null for a new one. It asks the name; Send by, a box for each channel; the subject and body
    an email carries; the text version a text and a chat channel carry, with the words texts end with as
    its hint; the mailing lists ($lists: each list in use, with its recipients, one still kept by the import
    drawn disabled; null where the lists cannot be read, when the field is drawn disabled and says so, and
    no list is sent); and for a chat channel, the rows of chat service and channel, as the notification page
    draws them ($transports: the message transports by name, or null where they are typed by id), shown by
    formFits.js only while Chat channel is ticked. A list the blast goes to that the answer does not hold is
    drawn ticked by its name, so saving keeps it. A new one carries $idempotencyKey, so a second press makes
    no second blast. After a refusal what was typed is put back and each field the API names is marked. A
    form's own page (<x-modal-page>), which the list and the blast's page open in a modal.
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
    $places = $blast?->sharedPlaces ?? [];
    $sentRows = old('places');
    $rowCount = count($places) + 1;
    if ($typed && is_array($sentRows) && $sentRows !== []) {
        $rowCount = max($rowCount, max(array_map('intval', array_keys($sentRows))) + 1);
    }
    $refusal = $faults->refusalFor($form);
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page :title="$title" id="blastForm" testid="blastForm" save="Save" :method="$blast === null ? 'post' : 'patch'"
                  :back="$blast === null ? route('admin.blasts.index') : route('admin.blasts.show', ['blastId' => $blast->id])"
                  :action="$blast === null ? route('admin.blasts.store') : route('admin.blasts.change', ['blastId' => $blast->id])"
                  :refusal="$refusal" :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\Blasts\SaveBlast::FORM, $blast?->etag)">
        <x-slot:line>It is kept as a draft. Nothing is sent until you press Send on its page.</x-slot:line>
        @if ($idempotencyKey !== null)
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @endif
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
            <p class="form-hint">Leave a row empty to remove it.</p>
            @if ($placesFault !== null)
                <div class="invalid-feedback d-block">{{ $placesFault }}</div>
            @endif
            @foreach (range(0, $rowCount - 1) as $row)
                @php
                    $place = $places[$row] ?? null;
                    $pluginField = 'places.'.$row.'.pluginId';
                    $placeField = 'places.'.$row.'.place';
                    $pluginFault = $faults->fieldFor($form, $pluginField);
                    $placeFault = $faults->fieldFor($form, $placeField);
                    $chosen = $typed ? (string) old($pluginField, '') : ($place?->pluginId ?? '');
                    $placeTyped = $typed ? (string) old($placeField, '') : ($place?->place ?? '');
                @endphp
                <div class="row g-2 mb-2" data-testid="blastPlace">
                    <div class="col-12 col-md-6">
                        <label class="form-label" for="blastPlacePlugin{{ $row }}">Chat service</label>
                        @if ($transports !== null)
                            <select @class(['form-select', 'is-invalid' => $pluginFault !== null]) id="blastPlacePlugin{{ $row }}" name="places[{{ $row }}][pluginId]" @if ($pluginFault !== null) aria-invalid="true" aria-describedby="blastPlacePlugin{{ $row }}Error" @endif>
                                <option value="">None</option>
                                @foreach ($transports as $transport)
                                    <option value="{{ $transport->id }}" @selected($chosen === $transport->id)>{{ $transport->name }}</option>
                                @endforeach
                                @if ($chosen !== '' && ! in_array($chosen, array_map(static fn (\App\ApiClient\Plugin $transport): string => $transport->id, $transports), true))
                                    <option value="{{ $chosen }}" selected>A chat service this page cannot name</option>
                                @endif
                            </select>
                        @else
                            <input type="text" @class(['form-control', 'is-invalid' => $pluginFault !== null]) id="blastPlacePlugin{{ $row }}" name="places[{{ $row }}][pluginId]" value="{{ $chosen }}" autocomplete="off" aria-describedby="blastPlacePlugin{{ $row }}Hint{{ $pluginFault !== null ? ' blastPlacePlugin'.$row.'Error' : '' }}" @if ($pluginFault !== null) aria-invalid="true" @endif>
                            <div class="form-hint" id="blastPlacePlugin{{ $row }}Hint">The chat plugin's id, from its page under Plugins.</div>
                        @endif
                        @if ($pluginFault !== null)
                            <div class="invalid-feedback" id="blastPlacePlugin{{ $row }}Error">{{ $pluginFault }}</div>
                        @endif
                    </div>
                    <div class="col-12 col-md-6">
                        <label class="form-label" for="blastPlaceName{{ $row }}">Channel</label>
                        <input type="text" @class(['form-control', 'is-invalid' => $placeFault !== null]) id="blastPlaceName{{ $row }}" name="places[{{ $row }}][place]" value="{{ $placeTyped }}" autocomplete="off" @if ($placeFault !== null) aria-invalid="true" aria-describedby="blastPlaceName{{ $row }}Error" @endif>
                        @if ($placeFault !== null)
                            <div class="invalid-feedback" id="blastPlaceName{{ $row }}Error">{{ $placeFault }}</div>
                        @endif
                    </div>
                </div>
            @endforeach
        </fieldset>
    </x-modal-page>
</x-layouts.admin>
