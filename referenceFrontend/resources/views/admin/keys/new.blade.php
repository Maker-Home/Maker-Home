{{--
    New API key (App\Http\Controllers\Admin\Keys\ShowNewIntegrationKey, API-22, PRM-12, D317), a new record's
    page that is its form: the record head (<x-record-head>, the part #keyNewHead) with Back alone ($steps),
    Create where Save stands, and no More and no Discard; its button can be pressed from the start. Where the
    person may not make a key ($saveWhyOff) the fields and Create are drawn disabled with the kit's words. It
    is one section, API key, so the head draws no links: its name, its permissions in the permissions component
    ($grid), a tick box form with no Advanced, its end, how long it may go unused before a warning, and the
    networks it may be used from.

    The form (#keyNewForm) is sent to this page's own address as a page (data-mh-page), so the dialog that
    confirms it is you, where the API asks for a recent one, stands over this page. It is marked shown once
    (data-mh-shown-once): the browser sends it itself, never a script, and the key it makes is never shown here,
    nor in a part or a modal, only on the whole page that answers it, or that answers the dialog. It carries no
    idempotency key: the API keeps no answer of the call that makes a key, since the answer holds the key's
    value, which is shown once and kept nowhere.

    The permissions are every one a role can give. One the maker's roles do not give them for every
    record (not in $given, the keys they do; null where their permissions could not be read, when none is
    held back) is drawn disabled, "Your roles don't give you this." The words over the permissions say what a key can
    do, and those under the end that a key that can see personal data needs one. A refusal of the API is
    drawn at the top of the form and beside the field it names, with what was typed kept.

    The mark of a first-party frontend ($mark, null where the catalogue does not hold it) is ticked under
    System, Also; beside it here the words that say such a key can sign people in, and the app it serves
    ($clients). Where no app is registered, or the caller may not list them ($clientsRefused), the mark is
    drawn disabled in the component with words that say why ($closed), the app's field disabled with the
    kit's sentence, and the form says to ask a system admin.

    Allowed networks (admin.keys.networks) names the building network, the key's own IP addresses and
    ranges, or both; left blank, the key is used from any network. It is drawn disabled, with the kit's
    sentence, where $mayManage says the person may not make keys.
--}}
@use('App\Http\Controllers\Admin\Keys\MakeIntegrationKey')
@php
    $refused = $faults->refusalFor(MakeIntegrationKey::FORM);
    $chosen = old('permissions', []);
    $chosen = is_array($chosen) ? array_values(array_filter($chosen, is_string(...))) : [];
    // A new key holds nothing yet: what comes back after a refusal is what was ticked, less what the maker
    // can't give, so nothing they lack is kept and sent again.
    $chosen = array_values(array_filter($chosen, static fn (string $key): bool => ($given === null || in_array($key, $given, true)) && ! isset($closed[$key])));
@endphp
<x-layouts.admin title="New API key">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
        <script src="/assets/permissions.js?v={{ (int) filemtime(public_path('assets/permissions.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head title="New API key" :steps="$steps" form="keyNewForm" save="Create" :save-why-off="$saveWhyOff" part="keyNewHead" :changed="$faults->form === MakeIntegrationKey::FORM" />
    <div class="mh-record">
        <form id="keyNewForm" class="mh-record__form" method="post" action="{{ route('admin.keys.make') }}" data-mh-page data-mh-shown-once data-testid="keyForm">
            @csrf
            @if ($refused !== null)
                <div class="mh-record__refusal" data-testid="keyRefused"><x-refusal :refusal="$refused" /></div>
            @endif
            <fieldset @disabled($saveWhyOff !== null) class="mh-record__fields">
                <x-record-section id="keyNewSection" title="API key" card testid="sectionKey">
                    @if ($saveWhyOff !== null)
                        <div class="form-hint mb-3" data-testid="keyNoPermission">{{ $saveWhyOff }}</div>
                    @else
                        <div class="form-hint mb-3" data-testid="keyNewLine">You may be asked to confirm it is you. The key is shown once, on the next page.</div>
                    @endif
                    <x-field field="name" id="keyName" label="Name" width="long" :value="old('name', '')" required maxlength="100" :error="$refused?->fields['name'] ?? null" />
                    <div class="mb-3" data-testid="keyPermissions">
                        <p class="form-label required mb-1">Permissions</p>
                        <div class="form-hint mb-2" id="keyPermissionsHint">A key can do whatever its permissions allow, payments included, except make tokens or keys. You can give it only permissions you have.</div>
                        <x-permissions :grid="$grid" id="keyPermissionsGrid" :given="$chosen" :holds="$given" :closed="$closed" name="permissions" testid="keyPermissionsGrid" />
                        <x-admin.field-error field="permissions" id="keyPermissionsError" />
                    </div>
                    @if ($mark !== null)
                        <fieldset class="mb-3" aria-describedby="keyMarkWarning keyClientError" data-testid="keyMark">
                            <legend class="form-label">Signing people in</legend>
                            <x-alert tone="warning" role="note" id="keyMarkWarning" data-testid="keyMarkWarning">
                                This is for a site that shows its own sign-in page. That site sees every password and code people type there. Tick it only for a site you run yourselves.
                            </x-alert>
                            @if ($clients !== [])
                                <p class="mb-2">To let this key sign people in, tick "{{ $mark->words }}" under System, then choose the app.</p>
                                <x-field field="clientId" id="keyClient" label="The app it is for" type="select" hint="Choose an app only if you ticked it. The key works for that app only, and that cannot be changed. Removing the app revokes the key." :error="$refused?->fields['clientId'] ?? null">
                                    <option value="" @selected(old('clientId', '') === '')>None: this key signs nobody in</option>
                                    @foreach ($clients as $client)
                                        <option value="{{ $client->id }}" @selected(old('clientId', '') === $client->id)>{{ $client->name }}</option>
                                    @endforeach
                                </x-field>
                            @elseif ($clientsRefused)
                                <x-field field="clientId" id="keyClient" label="The app it is for" type="select" no-permission testid="keyClient">
                                    <option value="">None: this key signs nobody in</option>
                                </x-field>
                                <p class="mb-0 mt-2" data-testid="keyMarkNoClients">You do not have permission to see the apps, so you cannot create a key that signs people in. Ask a system admin.</p>
                            @else
                                <p class="mb-0" data-testid="keyMarkNoClients">No app is registered yet. <a href="{{ route('admin.clients.new') }}" data-mh-modal data-mh-page>Register the site as an app</a> first, then come back to create its key.</p>
                            @endif
                        </fieldset>
                    @endif
                    <x-field field="expiresAt" id="keyExpiresAt" label="Expiration" type="datetime-local" width="medium" :value="old('expiresAt', '')" :error="$refused?->fields['expiresAt'] ?? null" hint="Leave empty for no expiration. A key that can see personal data needs an expiration date. The time is local time." />
                    @include('admin.keys.every', ['every' => old('heartbeatIntervalSeconds', ''), 'refused' => $refused])
                    @include('admin.keys.networks', ['networks' => \App\Support\Admin\KeyNetworks::drawn(request(), new \App\Support\Admin\KeyNetworks(false, [])), 'refused' => $refused, 'field' => 'allowedNetworks.ranges', 'disabled' => ! $mayManage, 'why' => $saveWhyOff])
                </x-record-section>
            </fieldset>
        </form>
    </div>
</x-layouts.admin>
