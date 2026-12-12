{{--
    One task list's settings (App\Http\Controllers\Admin\TaskLists\ShowTaskListSettings, QUE-3, QUE-4, SLK-6): the
    roles that work it and where it posts, with the form that changes them. It is a form's own page
    (<x-modal-page>): the list of task lists and the task list's own page open it in a modal, and it is a page of
    its own with script off. $taskList is readTaskList's answer;
    $roles the roles to choose from, a refusal, or null where the person may not list roles; $transports
    the message transports a destination can be at, the same. A role or a transport the task list names and
    the lists do not is shown by its id and kept. Where the person may not list roles, the roles' boxes
    are drawn disabled with the kit's sentence, and where they may not list plugins, so is each chat
    service, and "+ Add channel": each sends what the task list holds, so a save keeps it. The channels are
    the task list's rows, or one empty row where it has none, with Remove on each and "+ Add channel" under
    them (<x-repeater>, admin.taskLists.destinationRow). The form also carries the values it was drawn with. It is
    a full-width form: on a desktop who handles it stands beside what it sends.
--}}
@use('App\ApiClient\PostingMode')
@use('App\Http\Controllers\Admin\TaskLists\ChangeTaskList')
@use('App\Support\Admin\Words')
@use('App\Support\Api\ShownRefusal')
@php
    $key = $taskList->key instanceof \BackedEnum ? (string) $taskList->key->value : $taskList->key;
    $form = ChangeTaskList::FORM;
    $typed = $faults->form === $form;
    $roleList = is_array($roles) ? $roles : [];
    $knownRoles = array_map(static fn ($role): string => $role->id, $roleList);
    $otherRoles = array_values(array_diff($taskList->roleIds, $knownRoles));
    $ticked = $typed ? array_values(array_filter((array) old('roleIds', []), 'is_string')) : $taskList->roleIds;
    $drawnMode = $taskList->posting->mode instanceof PostingMode ? $taskList->posting->mode->value : $taskList->posting->mode;
    $mode = $typed ? (string) old('mode', '') : $drawnMode;
    $transportList = is_array($transports) ? $transports : [];
    $transportNames = [];
    foreach ($transportList as $transport) {
        $transportNames[$transport->id] = $transport->name;
    }
    foreach ($taskList->posting->destinations as $destination) {
        $transportNames[$destination->pluginId] ??= 'A chat service this page cannot name';
    }
    $rows = [];
    foreach ($taskList->posting->destinations as $destination) {
        $rows[] = ['pluginId' => $destination->pluginId, 'destination' => $destination->destination];
    }
    if ($typed) {
        $rows = [];
        foreach ((array) old('destinations', []) as $index => $oldRow) {
            $oldRow = is_array($oldRow) ? $oldRow : [];
            $rows[(int) $index] = ['pluginId' => is_string($oldRow['pluginId'] ?? null) ? $oldRow['pluginId'] : '', 'destination' => is_string($oldRow['destination'] ?? null) ? $oldRow['destination'] : ''];
        }
    }
@endphp
<x-layouts.admin :title="Words::of($key).': settings'" width="full">
    <x-modal-page operation="changeTaskList" :title="Words::of($key).': settings'" id="taskListSettings" testid="taskListSettingsForm" save="Save" width="full"
                  :back="route('admin.taskLists.index')"
                  :action="route('admin.taskLists.change', ['taskListKey' => $key])"
                  :refusal="$faults->refusalFor($form)" :etag="\App\Support\Admin\RecordTags::forForm(request(), $form, $taskList->etag)">
        <x-slot:line>Who handles it, and what it sends to chat</x-slot:line>
        @foreach ($taskList->roleIds as $roleId)
            <input type="hidden" name="{{ ChangeTaskList::DRAWN }}[roleIds][]" value="{{ $roleId }}">
        @endforeach
        <input type="hidden" name="{{ ChangeTaskList::DRAWN }}[mode]" value="{{ $drawnMode }}">
        @foreach ($taskList->posting->destinations as $index => $destination)
            <input type="hidden" name="{{ ChangeTaskList::DRAWN }}[destinations][{{ $index }}][pluginId]" value="{{ $destination->pluginId }}">
            <input type="hidden" name="{{ ChangeTaskList::DRAWN }}[destinations][{{ $index }}][destination]" value="{{ $destination->destination }}">
        @endforeach
        <div data-testid="taskListRoles">
            @if ($taskList->roleIds === [])
                <x-alert tone="warning" data-testid="givenToNoRole">No role handles {{ Words::of($key) }}, so nobody sees its tasks. Tick a role below.</x-alert>
            @endif
            <fieldset class="mb-3">
                <legend class="form-label">Roles that handle it</legend>
                @if ($roles instanceof ShownRefusal)
                    <x-refusal :refusal="$roles" />
                @elseif ($roles === null)
                    <p class="form-hint" id="rolesNoPermission">{{ \App\Support\Kit\NoPermission::WORDS }}</p>
                @endif
                @foreach ($roleList as $role)
                    <label class="form-check">
                        <input class="form-check-input" type="checkbox" name="roleIds[]" value="{{ $role->id }}" @checked(in_array($role->id, $ticked, true)) data-testid="taskListRole">
                        <span class="form-check-label">{{ $role->name }}</span>
                    </label>
                @endforeach
                @foreach ($otherRoles as $roleId)
                    <label class="form-check">
                        @if ($roles === null)
                            <input class="form-check-input" type="checkbox" value="{{ $roleId }}" @checked(in_array($roleId, $ticked, true)) disabled aria-describedby="rolesNoPermission" data-testid="taskListRole">
                            @if (in_array($roleId, $ticked, true))
                                <input type="hidden" name="roleIds[]" value="{{ $roleId }}">
                            @endif
                        @else
                            <input class="form-check-input" type="checkbox" name="roleIds[]" value="{{ $roleId }}" @checked(in_array($roleId, $ticked, true)) data-testid="taskListRole">
                        @endif
                        <span class="form-check-label">A role this page cannot name</span>
                    </label>
                @endforeach
                @if ($roleList === [] && $otherRoles === [])
                    <p class="mb-0">There are no roles yet.</p>
                @endif
            </fieldset>
        </div>
        <div data-testid="taskListPosting">
            <fieldset class="mb-3">
                <legend class="form-label required">What it sends to chat</legend>
                @if (PostingMode::tryFrom($drawnMode) === null)
                    <p data-testid="unknownMode">This list sends to chat in a way this page does not know. Saving replaces it with your choice below.</p>
                @endif
                @foreach (PostingMode::cases() as $case)
                    <label class="form-check">
                        <input @class(['form-check-input', 'is-invalid' => $faults->fieldFor($form, 'posting.mode') !== null]) type="radio" name="mode" value="{{ $case->value }}" required @checked($mode === $case->value)>
                        <span class="form-check-label">@include('admin.taskLists.posting', ['mode' => $case, 'short' => true])</span>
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
                <x-repeater name="destinations" thing="channel" :rows="$rows" :blank="['pluginId' => '', 'destination' => '']" row="admin.taskLists.destinationRow"
                            :with="['form' => $form, 'faults' => $faults, 'transportNames' => $transportNames, 'transports' => $transports]" :disabled="$transports === null ? 'transportsNoPermission' : null" />
                <div class="form-hint">The channel's name or id in the chat service.</div>
            </fieldset>
        </div>
    </x-modal-page>
</x-layouts.admin>
