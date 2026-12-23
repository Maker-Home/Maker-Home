{{--
    New API key, a new record's page that is its form: its name, its permissions, its end, how long it may go
    unused before a warning, and the networks it may be used from (API-22, PRM-12, SEC-60). $steps is
    the way back; $saveWhyOff why Create is drawn disabled; $grid the permissions component, a tick box form
    with no Advanced, every permission a role can give, one the maker's roles do not give them for every record
    drawn disabled, "Your roles don't give you this."; $given the permissions the maker's roles give, or null
    where they could not be read, when none is held back; $mark the mark of a first-party frontend, or null
    where the catalogue does not hold it, ticked under System with the words that such a key can sign people in;
    $clients the apps it may serve, $clientsRefused whether they could not be listed, and $closed the words that
    say why the mark is then drawn disabled and the form says to ask a system admin; $mayManage whether the
    person may make keys, Allowed networks drawn disabled with the kit's sentence where not. The form is sent to
    this page's own address as a page, so the dialog that confirms it is you stands over this page; it is marked
    shown once, so the browser sends it itself and the key is shown only on the whole page that answers; and it
    carries no idempotency key, since the API keeps no answer of the call that makes a key. A refusal is drawn
    at the top of the form and beside the field it names, with what was typed kept.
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
                        <x-feature::permissions.permissions :grid="$grid" id="keyPermissionsGrid" :given="$chosen" :holds="$given" :closed="$closed" name="permissions" testid="keyPermissionsGrid" />
                        <x-field-error field="permissions" id="keyPermissionsError" />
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
                    <x-field field="expiresAt" id="keyExpiresAt" label="Expiration" type="datetime-local" width="medium" :value="old('expiresAt', '')" :error="$refused?->fields['expiresAt'] ?? null" hint="Leave empty for no expiration. The time is local time." />
                    @include('admin.keys.every', ['every' => old('heartbeatIntervalSeconds', ''), 'refused' => $refused])
                    @include('admin.keys.networks', ['networks' => \App\Support\Admin\KeyNetworks::drawn(request(), new \App\Support\Admin\KeyNetworks(false, [])), 'refused' => $refused, 'field' => 'allowedNetworks.ranges', 'disabled' => ! $mayManage, 'why' => $saveWhyOff])
                </x-record-section>
            </fieldset>
        </form>
    </div>
</x-layouts.admin>
