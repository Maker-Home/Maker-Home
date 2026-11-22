{{--
    The form that makes an integration key (App\Http\Controllers\Admin\Keys\ShowNewIntegrationKey): its
    name, its permissions from the catalogue, grouped by area and each named by its meaning, its end and
    how long it may go unused before a warning. It is a form's own page (<x-modal-page>): the list opens
    it in a modal, and it is a page of its own with script off. The key it makes is never shown here, nor
    in the modal: the form is marked shown once (`shownOnce`, data-mh-shown-once), so the browser sends it
    itself and the key is shown on the whole page that answers it, or that answers the dialog that confirms
    it is you where the API asks for a recent one.

    The permissions are every one a role can give. One the maker's roles do not give them for every
    record (not in $given, the keys they do; null where their permissions could not be read, when none is
    held back) is drawn disabled, with words that say so. The words over the permissions say what a key can
    do, and those under the end that a key that can see personal data needs one. A refusal of the API is
    drawn beside the field it names.

    The mark of a first-party frontend ($mark, null where the catalogue does not hold it) stands apart,
    under the words that say such a key can sign people in, and is offered only beside the apps it may
    serve ($clients). Where the caller may not list them ($clientsRefused), the box and the app's field are
    drawn disabled, with the kit's sentence, and the form says to ask a system admin.

    Allowed networks (admin.keys.networks) names the building network, the key's own IP addresses and
    ranges, or both; left blank, the key is used from any network. It is drawn disabled, with the kit's
    sentence, where $mayManage says the person may not make keys.
--}}
@use('App\Support\Admin\Words')
@php
    $refused = app(\App\Services\Admin\AdminFeedback::class)->refusal();
    $chosen = old('permissions', []);
    $chosen = is_array($chosen) ? $chosen : [];
    $byArea = [];
    foreach ($permissions as $permission) {
        $byArea[Words::of($permission->area)][] = $permission;
    }
@endphp
<x-layouts.admin title="New API key" width="reading">
    <x-modal-page title="New API key" id="newKey" testid="keyForm" save="Create the key" shown-once
                  :back="route('admin.keys.index')"
                  :action="route('admin.keys.make')"
                  :refusal="$refused">
        <x-slot:line>You may be asked to confirm it is you. The key is shown once, on the next page.</x-slot:line>
        <div class="mb-3">
            <label class="form-label required" for="keyName">Name</label>
            <input type="text" @class(['form-control', 'is-invalid' => $refused?->concerns('name')]) id="keyName" name="name" value="{{ old('name', '') }}" required maxlength="100" aria-describedby="keyNameError">
            <x-admin.field-error field="name" id="keyNameError" />
        </div>
        <fieldset class="mb-3" aria-describedby="keyPermissionsHint keyPermissionsError">
            <legend class="form-label required">Permissions</legend>
            <div class="form-hint mb-2" id="keyPermissionsHint">A key can do whatever its permissions allow, payments included, except make tokens or keys. You can give it only permissions you have.</div>
            @foreach ($byArea as $area => $inArea)
                <div class="mb-2" role="group" aria-label="{{ $area }}">
                    <div class="fw-bold mb-1">{{ $area }}</div>
                    @foreach ($inArea as $permission)
                        @php($notGiven = $given !== null && ! in_array($permission->key, $given, true))
                        <label class="form-check">
                            @if ($notGiven)
                                <input class="form-check-input" type="checkbox" value="{{ $permission->key }}" disabled aria-describedby="keyNotGiven-{{ $loop->parent->index }}-{{ $loop->index }}" data-testid="permissionNotGiven">
                            @else
                                <input class="form-check-input" type="checkbox" name="permissions[]" value="{{ $permission->key }}" @checked(in_array($permission->key, $chosen, true))>
                            @endif
                            <span class="form-check-label">{{ $permission->meaning }}@if ($permission->readsPersonalData) <span class="badge bg-warning-lt">Can see personal data</span>@endif</span>
                            @if ($notGiven)
                                <span class="form-hint d-block" id="keyNotGiven-{{ $loop->parent->index }}-{{ $loop->index }}">Your roles don't give you this.</span>
                            @endif
                        </label>
                    @endforeach
                </div>
            @endforeach
            <x-admin.field-error field="permissions" id="keyPermissionsError" />
        </fieldset>
        @if ($mark !== null)
            <fieldset class="mb-3" aria-describedby="keyMarkWarning keyClientError" data-testid="keyMark">
                <legend class="form-label">Signing people in</legend>
                <div class="alert alert-warning" role="note" id="keyMarkWarning" data-testid="keyMarkWarning">
                    This is for a site that shows its own sign-in page. That site sees every password and code people type there. Tick it only for a site you run yourselves.
                </div>
                @if ($clients !== [])
                    <label class="form-check">
                        <input class="form-check-input" type="checkbox" name="permissions[]" value="{{ $mark->key }}" @checked(in_array($mark->key, $chosen, true))>
                        <span class="form-check-label">Let this key sign people in</span>
                    </label>
                    <label class="form-label mt-2" for="keyClient">The app it is for</label>
                    <select @class(['form-select', 'is-invalid' => $refused?->concerns('clientId')]) id="keyClient" name="clientId" aria-describedby="keyClientHint keyClientError">
                        <option value="" @selected(old('clientId', '') === '')>None: this key signs nobody in</option>
                        @foreach ($clients as $client)
                            <option value="{{ $client->id }}" @selected(old('clientId', '') === $client->id)>{{ $client->name }}</option>
                        @endforeach
                    </select>
                    <div class="form-hint" id="keyClientHint">Choose an app only if you ticked the box above. The key works for that app only, and that cannot be changed. Removing the app revokes the key.</div>
                    <x-admin.field-error field="clientId" id="keyClientError" />
                @elseif ($clientsRefused)
                    <label class="form-check">
                        <input class="form-check-input" type="checkbox" disabled>
                        <span class="form-check-label">Let this key sign people in</span>
                    </label>
                    <label class="form-label mt-2" for="keyClient">The app it is for</label>
                    <select class="form-select" id="keyClient" disabled aria-describedby="keyClientHint" data-testid="keyClient">
                        <option value="">None: this key signs nobody in</option>
                    </select>
                    <div class="form-hint" id="keyClientHint">{{ \App\Support\Kit\NoPermission::WORDS }}</div>
                    <p class="mb-0 mt-2" data-testid="keyMarkNoClients">You do not have permission to see the apps, so you cannot create a key that signs people in. Ask a system admin.</p>
                @else
                    <p class="mb-0" data-testid="keyMarkNoClients">No app is registered yet. <a href="{{ route('admin.clients.new') }}" data-mh-modal data-mh-page>Register the site as an app</a> first, then come back to create its key.</p>
                @endif
            </fieldset>
        @endif
        <div class="mb-3">
            <label class="form-label" for="keyExpiresAt">Expiration</label>
            <input type="datetime-local" @class(['form-control', 'is-invalid' => $refused?->concerns('expiresAt')]) id="keyExpiresAt" name="expiresAt" value="{{ old('expiresAt', '') }}" aria-describedby="keyEndsAtHint keyExpiresAtError">
            <div class="form-hint" id="keyEndsAtHint">Leave empty for no expiration. A key that can see personal data needs an expiration date. The time is local time.</div>
            <x-admin.field-error field="expiresAt" id="keyExpiresAtError" />
        </div>
        @include('admin.keys.every', ['every' => old('heartbeatIntervalSeconds', ''), 'refused' => $refused])
        @include('admin.keys.networks', ['networks' => \App\Support\Admin\KeyNetworks::drawn(request(), new \App\Support\Admin\KeyNetworks(false, [])), 'refused' => $refused, 'field' => 'allowedNetworks.ranges', 'disabled' => ! $mayManage])
    </x-modal-page>
</x-layouts.admin>
