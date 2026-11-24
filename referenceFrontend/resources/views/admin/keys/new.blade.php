{{--
    The form that makes an integration key (App\Http\Controllers\Admin\Keys\ShowNewIntegrationKey): its
    name, its permissions in the permissions component ($grid), a tick box form with no Advanced, its end and
    how long it may go unused before a warning. It is a form's own page (<x-modal-page>): the list opens
    it in a modal, and it is a page of its own with script off. The key it makes is never shown here, nor
    in the modal: the form is marked shown once (`shownOnce`, data-mh-shown-once), so the browser sends it
    itself and the key is shown on the whole page that answers it, or that answers the dialog that confirms
    it is you where the API asks for a recent one.

    The permissions are every one a role can give. One the maker's roles do not give them for every
    record (not in $given, the keys they do; null where their permissions could not be read, when none is
    held back) is drawn disabled, "Your roles don't give you this." The words over the permissions say what a key can
    do, and those under the end that a key that can see personal data needs one. A refusal of the API is
    drawn beside the field it names.

    The mark of a first-party frontend ($mark, null where the catalogue does not hold it) is ticked under
    System, Also; beside it here the words that say such a key can sign people in, and the app it serves
    ($clients). Where no app is registered, or the caller may not list them ($clientsRefused), the mark is
    drawn disabled in the component with words that say why ($closed), the app's field disabled with the
    kit's sentence, and the form says to ask a system admin.

    Allowed networks (admin.keys.networks) names the building network, the key's own IP addresses and
    ranges, or both; left blank, the key is used from any network. It is drawn disabled, with the kit's
    sentence, where $mayManage says the person may not make keys.
--}}
@php
    $refused = app(\App\Services\Admin\AdminFeedback::class)->refusal();
    $chosen = old('permissions', []);
    $chosen = is_array($chosen) ? array_values(array_filter($chosen, is_string(...))) : [];
    // A new key holds nothing yet: what comes back after a refusal is what was ticked, less what the maker
    // can't give, so nothing they lack is kept and sent again.
    $chosen = array_values(array_filter($chosen, static fn (string $key): bool => ($given === null || in_array($key, $given, true)) && ! isset($closed[$key])));
@endphp
<x-layouts.admin title="New API key">
    <x-slot:scripts>
        <script src="/assets/permissions.js?v={{ (int) filemtime(public_path('assets/permissions.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page title="New API key" id="newKey" testid="keyForm" save="Create the key" shown-once width="full"
                  :back="route('admin.keys.index')"
                  :action="route('admin.keys.make')"
                  :refusal="$refused">
        <x-slot:line>You may be asked to confirm it is you. The key is shown once, on the next page.</x-slot:line>
        <div>
        <div class="mb-3">
            <label class="form-label required" for="keyName">Name</label>
            <input type="text" @class(['form-control', 'is-invalid' => $refused?->concerns('name')]) id="keyName" name="name" value="{{ old('name', '') }}" required maxlength="100" aria-describedby="keyNameError">
            <x-admin.field-error field="name" id="keyNameError" />
        </div>
        <div class="mb-3" data-testid="keyPermissions">
            <p class="form-label required mb-1">Permissions</p>
            <div class="form-hint mb-2" id="keyPermissionsHint">A key can do whatever its permissions allow, payments included, except make tokens or keys. You can give it only permissions you have.</div>
            <x-permissions :grid="$grid" id="keyPermissionsGrid" :given="$chosen" :holds="$given" :closed="$closed" name="permissions" testid="keyPermissionsGrid" />
            <x-admin.field-error field="permissions" id="keyPermissionsError" />
        </div>
        @if ($mark !== null)
            <fieldset class="mb-3" aria-describedby="keyMarkWarning keyClientError" data-testid="keyMark">
                <legend class="form-label">Signing people in</legend>
                <div class="alert alert-warning" role="note" id="keyMarkWarning" data-testid="keyMarkWarning">
                    This is for a site that shows its own sign-in page. That site sees every password and code people type there. Tick it only for a site you run yourselves.
                </div>
                @if ($clients !== [])
                    <p class="mb-2">To let this key sign people in, tick "{{ $mark->words }}" under System, then choose the app.</p>
                    <label class="form-label mt-2" for="keyClient">The app it is for</label>
                    <select @class(['form-select', 'is-invalid' => $refused?->concerns('clientId')]) id="keyClient" name="clientId" aria-describedby="keyClientHint keyClientError">
                        <option value="" @selected(old('clientId', '') === '')>None: this key signs nobody in</option>
                        @foreach ($clients as $client)
                            <option value="{{ $client->id }}" @selected(old('clientId', '') === $client->id)>{{ $client->name }}</option>
                        @endforeach
                    </select>
                    <div class="form-hint" id="keyClientHint">Choose an app only if you ticked it. The key works for that app only, and that cannot be changed. Removing the app revokes the key.</div>
                    <x-admin.field-error field="clientId" id="keyClientError" />
                @elseif ($clientsRefused)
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
        </div>
    </x-modal-page>
</x-layouts.admin>
