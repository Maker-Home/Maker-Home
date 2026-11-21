{{--
    One queue's settings (App\Http\Controllers\Admin\Queues\ShowQueueSettings, QUE-3, QUE-4, SLK-6): the
    roles that work it and where it posts, with the form that changes them. It is a form's own page
    (<x-modal-page>): the list of queues and the queue's own page open it in a modal, and it is a page of
    its own with script off. $queue is readQueue's answer;
    $roles the roles to choose from, a refusal, or null where the person may not list roles; $transports
    the message transports a shared place can be at, the same. A role or a transport the queue names and
    the lists do not is shown by its id and kept. Where the person may not list roles, the roles' boxes
    are drawn disabled with the kit's sentence, and where they may not list plugins, so is each chat
    service: each sends what the queue holds, so a save keeps it. The form also carries the values it
    was drawn with.
--}}
@use('App\ApiClient\PostingMode')
@use('App\Http\Controllers\Admin\Queues\ChangeQueue')
@use('App\Http\Controllers\Admin\Queues\ShowQueueSettings')
@use('App\Support\Admin\Words')
@use('App\Support\Api\ShownRefusal')
@php
    $key = $queue->key instanceof \BackedEnum ? (string) $queue->key->value : $queue->key;
    $form = ChangeQueue::FORM;
    $typed = $faults->form === $form;
    $roleList = is_array($roles) ? $roles : [];
    $knownRoles = array_map(static fn ($role): string => $role->id, $roleList);
    $otherRoles = array_values(array_diff($queue->roleIds, $knownRoles));
    $ticked = $typed ? array_values(array_filter((array) old('roleIds', []), 'is_string')) : $queue->roleIds;
    $drawnMode = $queue->posting->mode instanceof PostingMode ? $queue->posting->mode->value : $queue->posting->mode;
    $mode = $typed ? (string) old('mode', '') : $drawnMode;
    $transportList = is_array($transports) ? $transports : [];
    $transportNames = [];
    foreach ($transportList as $transport) {
        $transportNames[$transport->id] = $transport->name;
    }
    foreach ($queue->posting->sharedPlaces as $place) {
        $transportNames[$place->pluginId] ??= 'A chat service this page cannot name';
    }
    $rows = [];
    foreach ($queue->posting->sharedPlaces as $place) {
        $rows[] = ['pluginId' => $place->pluginId, 'place' => $place->place];
    }
    for ($extra = 0; $extra < ShowQueueSettings::NEW_PLACES && count($rows) < ShowQueueSettings::MOST_PLACES; $extra++) {
        $rows[] = ['pluginId' => '', 'place' => ''];
    }
    if ($typed) {
        $oldRows = old('places', []);
        foreach ($rows as $index => $row) {
            $oldRow = is_array($oldRows) && is_array($oldRows[$index] ?? null) ? $oldRows[$index] : [];
            $rows[$index] = ['pluginId' => is_string($oldRow['pluginId'] ?? null) ? $oldRow['pluginId'] : '', 'place' => is_string($oldRow['place'] ?? null) ? $oldRow['place'] : ''];
        }
    }
@endphp
<x-layouts.admin :title="Words::of($key).': settings'" width="reading">
    @include('admin.shared.done')
    <x-modal-page :title="Words::of($key).': settings'" id="queueSettings" testid="queueSettingsForm" save="Save the settings"
                  :back="route('admin.queues.index')"
                  :action="route('admin.queues.change', ['queueKey' => $key])"
                  :refusal="$faults->refusalFor($form)" :etag="\App\Support\Admin\RecordTags::forForm(request(), $form, $queue->etag)">
        <x-slot:line>Who handles it, and what it sends to chat</x-slot:line>
        @if ($queue->roleIds === [])
            <div class="alert alert-warning" role="status" data-testid="givenToNoRole">No role handles {{ Words::of($key) }}, so nobody sees its items. Tick a role below.</div>
        @endif
        @foreach ($queue->roleIds as $roleId)
            <input type="hidden" name="{{ ChangeQueue::DRAWN }}[roleIds][]" value="{{ $roleId }}">
        @endforeach
        <input type="hidden" name="{{ ChangeQueue::DRAWN }}[mode]" value="{{ $drawnMode }}">
        @foreach ($queue->posting->sharedPlaces as $index => $place)
            <input type="hidden" name="{{ ChangeQueue::DRAWN }}[places][{{ $index }}][pluginId]" value="{{ $place->pluginId }}">
            <input type="hidden" name="{{ ChangeQueue::DRAWN }}[places][{{ $index }}][place]" value="{{ $place->place }}">
        @endforeach
        <fieldset class="mb-3">
            <legend class="form-label">Roles that handle it</legend>
            @if ($roles instanceof ShownRefusal)
                <x-refusal :refusal="$roles" />
            @elseif ($roles === null)
                <p class="form-hint" id="rolesNoPermission">{{ \App\Support\Kit\NoPermission::WORDS }}</p>
            @endif
            @foreach ($roleList as $role)
                <label class="form-check">
                    <input class="form-check-input" type="checkbox" name="roleIds[]" value="{{ $role->id }}" @checked(in_array($role->id, $ticked, true)) data-testid="queueRole">
                    <span class="form-check-label">{{ $role->name }}</span>
                </label>
            @endforeach
            @foreach ($otherRoles as $roleId)
                <label class="form-check">
                    @if ($roles === null)
                        <input class="form-check-input" type="checkbox" value="{{ $roleId }}" @checked(in_array($roleId, $ticked, true)) disabled aria-describedby="rolesNoPermission" data-testid="queueRole">
                        @if (in_array($roleId, $ticked, true))
                            <input type="hidden" name="roleIds[]" value="{{ $roleId }}">
                        @endif
                    @else
                        <input class="form-check-input" type="checkbox" name="roleIds[]" value="{{ $roleId }}" @checked(in_array($roleId, $ticked, true)) data-testid="queueRole">
                    @endif
                    <span class="form-check-label">A role this page cannot name</span>
                </label>
            @endforeach
            @if ($roleList === [] && $otherRoles === [])
                <p class="mb-0">There are no roles yet.</p>
            @endif
        </fieldset>
        <fieldset class="mb-3">
            <legend class="form-label required">What it sends to chat</legend>
            @if (PostingMode::tryFrom($drawnMode) === null)
                <p data-testid="unknownMode">This list sends to chat in a way this page does not know. Saving replaces it with your choice below.</p>
            @endif
            @foreach (PostingMode::cases() as $case)
                <label class="form-check">
                    <input @class(['form-check-input', 'is-invalid' => $faults->fieldFor($form, 'posting.mode') !== null]) type="radio" name="mode" value="{{ $case->value }}" required @checked($mode === $case->value)>
                    <span class="form-check-label">@include('admin.queues.posting', ['mode' => $case, 'short' => true])</span>
                </label>
            @endforeach
            @if ($faults->fieldFor($form, 'posting.mode') !== null)
                <div class="invalid-feedback d-block">{{ $faults->fieldFor($form, 'posting.mode') }}</div>
            @endif
            <div class="form-hint">Personal details are sent only to a private admin channel.</div>
        </fieldset>
        <fieldset class="mb-3">
            <legend class="form-label">Channels it sends to</legend>
            @if ($transports instanceof ShownRefusal)
                <x-refusal :refusal="$transports" />
            @elseif ($transports === null)
                <p class="form-hint" id="transportsNoPermission">{{ \App\Support\Kit\NoPermission::WORDS }}</p>
            @endif
            @foreach ($rows as $index => $row)
                @php($placeFault = $faults->fieldFor($form, 'posting.sharedPlaces.'.$index.'.place') ?? $faults->fieldFor($form, 'posting.sharedPlaces.'.$index.'.pluginId'))
                <div class="row g-2 mb-2" data-testid="sharedPlace">
                    <div class="col-12 col-md-5">
                        <label class="form-label" for="place-{{ $index }}-pluginId">Chat service {{ $index + 1 }}</label>
                        @if ($transports === null)
                            <select @class(['form-select', 'is-invalid' => $placeFault !== null]) id="place-{{ $index }}-pluginId" disabled aria-describedby="transportsNoPermission" data-testid="placePlugin">
                                <option value="">None</option>
                                @foreach ($transportNames as $pluginId => $name)
                                    <option value="{{ $pluginId }}" @selected($row['pluginId'] === $pluginId)>{{ $name }}</option>
                                @endforeach
                            </select>
                            <input type="hidden" name="places[{{ $index }}][pluginId]" value="{{ $row['pluginId'] }}">
                        @else
                            <select @class(['form-select', 'is-invalid' => $placeFault !== null]) id="place-{{ $index }}-pluginId" name="places[{{ $index }}][pluginId]" data-testid="placePlugin">
                                <option value="">None</option>
                                @foreach ($transportNames as $pluginId => $name)
                                    <option value="{{ $pluginId }}" @selected($row['pluginId'] === $pluginId)>{{ $name }}</option>
                                @endforeach
                            </select>
                        @endif
                    </div>
                    <div class="col-12 col-md-7">
                        <label class="form-label" for="place-{{ $index }}-place">Channel {{ $index + 1 }}</label>
                        <input type="text" @class(['form-control', 'is-invalid' => $placeFault !== null]) id="place-{{ $index }}-place" name="places[{{ $index }}][place]" value="{{ $row['place'] }}" maxlength="200" autocomplete="off"
                               @if ($placeFault !== null) aria-invalid="true" aria-describedby="place-{{ $index }}-error" @endif>
                        @if ($placeFault !== null)
                            <div class="invalid-feedback" id="place-{{ $index }}-error">{{ $placeFault }}</div>
                        @endif
                    </div>
                </div>
            @endforeach
            <div class="form-hint">The channel's name or id in the chat service. Leave a row empty to remove it.</div>
        </fieldset>
    </x-modal-page>
</x-layouts.admin>
