{{--
    One integration key, a page that is its form (App\Http\Controllers\Admin\Keys\ShowIntegrationKey, API-22,
    INT-14, SEC-60, ADM-1, D317). Under its head (<x-record-head>, the part #keyHead), which stays in view: the way
    back and stepping ($steps), its name, and in the head's line how it stands (<x-admin.key-state>, in $tone),
    with a mark where its maker can no longer back it and one where it can see personal data; Save, which sends
    the form, with Discard and "Unsaved changes", drawn disabled with $saveWhyOff where the person may not change
    keys; and More. A key that works ($working) has Save, and holds Replace the key and Revoke the key in More; a
    key past its end has no Save and holds Revoke the key alone; a revoked key has neither Save nor More. Replace
    the key is an "are you sure" box sent as a page of its own (page), so a replaced key's new value is shown on
    the whole page that answers, never in a box or a part. Revoke the key is an "are you sure" box that carries
    the key's version tag as it was read and redraws the head and the form (ShowIntegrationKey::DETAILS), the
    page asking first where the form holds changes not saved. Each is drawn disabled with the kit's sentence for
    a person who may not make its call, and says it may ask to confirm it is you. Where the key is this site's
    own ($ownKey), the page and both boxes say what stops, and say that a system admin must act on the server.
    Every address of the page that comes back to it keeps where it was opened from ($kept).

    Over the form, a key tied to a piece of hardware says "Key of" the hardware's name, with a link to the
    piece's page, and is changed, replaced and revoked here as any key. The part #keyDetails holds the form
    (#keyForm, PATCH to the page's own address, acting in place), with $etag, its refusal, the line that the
    other changes were saved ($othersSaved), the place it was opened from as a hidden field, so it survives the
    dialog that confirms it is you, and in hidden fields the name, how often it calls and the networks as drawn
    ($drawn), so a form sent unchanged sends nothing. Its section, API key, holds Name, Warn if not used for
    (admin.keys.every) and Allowed networks (admin.keys.networks), open where $fieldsOpen; over them one line:
    for a key that no longer works, why it can't be changed ($stateWhyOff), with the fields disabled and no words
    of permission; for a person who may not change keys, the kit's words ($saveWhyOff), which the networks
    repeat; otherwise what cannot be changed. Then, as text, whether
    it signs people in and for which client ($clientName, null where the caller may not list it), who made it
    ($maker, null where the API does not let the caller see their name), when it was made and last used, its
    expiration, which cannot be changed, and its Key ID. After a refusal what was typed is put back and each field
    the API names is marked.

    After the form, the section Permissions draws what it was given in the permissions component, read only and
    with no Advanced ($grid): filled where given, amber where given and not usable now ($unusable), with "Not
    usable now" at the right of such a permission; where the catalogue could not be read ($grid null), how many
    it was given and can use now. A key's permissions are fixed when it is made. Then the section Unusual
    activity.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@use('App\Http\Controllers\Admin\Keys\ChangeIntegrationKey')
@use('App\Http\Controllers\Admin\Keys\ShowIntegrationKey')
@use('App\Support\Admin\KeyNetworks')
@use('App\Support\Admin\Lists\ListAddress')
@use('App\Support\Admin\RecordTags')
@use('App\Support\Admin\Words')
@use('App\Support\Kit\NoPermission')
@php
    $form = ChangeIntegrationKey::FORM;
    $refused = $faults->refusalFor($form);
    $live = $key->revokedAt === null;
@endphp
<x-layouts.admin :title="$key->name">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
        <script src="/assets/permissions.js?v={{ (int) filemtime(public_path('assets/permissions.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="$key->name" :steps="$steps" part="keyHead" :tone="$tone" :form="$working ? ShowIntegrationKey::FORM_ID : null" :save-why-off="$saveWhyOff"
                   :sections="['keySection' => 'API key', 'keyPermissionsSection' => 'Permissions', 'keyUnusualSection' => 'Unusual activity']"
                   :discard="route('admin.keys.show', ['integrationKeyId' => $key->id, ...$kept])" :redraw="ShowIntegrationKey::DETAILS" :changed="$faults->form === $form">
        <x-slot:line>
            <x-admin.key-state :key="$key" :since="true" />
            @if ($key->outlivesMaker)
                <x-status tone="danger" data-testid="keyOutlivesMaker">Maker can no longer back it</x-status>
            @endif
            @if ($key->readsPersonalData)
                <x-status tone="warning" data-testid="keyReadsPersonalData">Can see personal data</x-status>
            @endif
        </x-slot:line>
        @if ($live)
            <x-slot:actions>
                @if ($working)
                    {{-- A key sent to its hardware is replaced on the hardware's page, which sends the new one (HW-4). --}}
                    <x-permitted-action item operation="replaceIntegrationKey" label="Replace the key" testid="replaceKey">
                    <x-permitted-action item operation="replaceIntegrationKey" label="Replace the key" testid="replaceKey"
                                        :when="$key->hardware === null || ! \App\Support\Admin\HardwareWords::typeSendsKey($key->hardware->type)" words="Replace it on its hardware's page, which sends the new key">
                        <x-confirm-action item id="replaceKey" testid="replaceKey" label="Replace the key" :title="'Replace '.$key->name.'?'" confirm="Replace" tone="primary" page
                                          :action="route('admin.keys.replace', ['integrationKeyId' => $key->id, ...$kept])">
                            <x-slot:fields>@isset($kept[ListAddress::FIELD])<input type="hidden" name="{{ ListAddress::FIELD }}" value="{{ $kept[ListAddress::FIELD] }}">@endisset</x-slot:fields>
                            <p>The key gets a new value, shown once on the next page. The old value stops working immediately. You may be asked to confirm it is you.</p>
                            <p @class(['mb-0' => ! $ownKey]) data-testid="replaceKeyWords">A key can do whatever its permissions allow, payments included, except make tokens or keys. You can give it only permissions you have.</p>
                            @if ($ownKey)
                                <p class="text-danger mb-0" data-testid="ownKeyReplaceWarning">This is the key this site itself uses. The old value stops working immediately, so every page of this site fails until a system admin gives the site the new value and restarts it. Copy the new value from the next page before you leave it. The install guide says how.</p>
                            @endif
                        </x-confirm-action>
                    </x-permitted-action>
                    </x-permitted-action>
                @endif
                <x-permitted-action item operation="revokeIntegrationKey" label="Revoke the key" testid="revokeKey">
                    <x-confirm-action item id="revokeKey" testid="revokeKey" label="Revoke the key" :title="'Revoke '.$key->name.'?'" confirm="Revoke" method="delete" :target="\App\Http\Controllers\Admin\Keys\ShowIntegrationKey::DETAILS"
                                      :action="route('admin.keys.revoke', ['integrationKeyId' => $key->id, ...$kept])"
                                      :etag="RecordTags::forForm(request(), null, $key->etag)">
                        <x-slot:fields>@isset($kept[ListAddress::FIELD])<input type="hidden" name="{{ ListAddress::FIELD }}" value="{{ $kept[ListAddress::FIELD] }}">@endisset</x-slot:fields>
                        <p @class(['mb-0' => ! $ownKey])>The key stops working immediately, for good. It stays in the list as revoked. You may be asked to confirm it is you.</p>
                        @if ($ownKey && $key->firstParty && $key->clientId !== null)
                            <p class="text-danger mb-0" data-testid="ownKeyRevokeWarning">This is the key this site itself uses, and nobody can sign in to this site without it. Revoking it stops every page of this site immediately, for you and everyone else. The site stays down until a system admin creates a new key for it on the server. The install guide says how.</p>
                        @elseif ($ownKey)
                            <p class="text-danger mb-0" data-testid="ownKeyRevokeWarning">This is the key this site itself uses. Revoking it stops every page of this site immediately, for you and everyone else. The site stays down until a system admin creates a new key for it on the server. The install guide says how.</p>
                        @endif
                    </x-confirm-action>
                </x-permitted-action>
            </x-slot:actions>
        @endif
    </x-record-head>
    <div class="mh-record">
        @if ($key->hardware !== null)
            <p data-testid="keyForHardware">Key of <a href="{{ route('admin.hardware.show', ['hardwareId' => $key->hardware->id]) }}">{{ $key->hardware->name }}</a></p>
        @endif
        @if ($ownKey)
            <x-alert tone="warning" role="note" data-testid="ownKey">This is the key this site itself uses to reach the server. Replacing or revoking it stops every page of this site immediately.</x-alert>
        @endif
        <div id="keyDetails" data-mh-part>
            <form id="{{ ShowIntegrationKey::FORM_ID }}" class="mh-record__form" method="post" action="{{ route('admin.keys.change', ['integrationKeyId' => $key->id, ...$kept]) }}"
                  data-mh-target="{{ \App\Http\Controllers\Admin\Keys\ShowIntegrationKey::DETAILS }}" data-testid="keyForm">
                @csrf
                @method('PATCH')
                <x-record-tag :etag="$etag" />
                @if (isset($kept[ListAddress::FIELD]))
                    <input type="hidden" name="{{ ListAddress::FIELD }}" value="{{ $kept[ListAddress::FIELD] }}">
                @endif
                <input type="hidden" name="{{ ChangeIntegrationKey::DRAWN_NAME }}" value="{{ $key->name }}">
                <input type="hidden" name="{{ ChangeIntegrationKey::DRAWN_EVERY }}" value="{{ $key->heartbeatIntervalSeconds ?? '' }}">
                <input type="hidden" name="{{ ChangeIntegrationKey::DRAWN_BUILDING }}" value="{{ $drawn->buildingNetwork ? '1' : '0' }}">
                <input type="hidden" name="{{ ChangeIntegrationKey::DRAWN_RANGES }}" value="{{ $drawn->lines() }}">
                @if ($refused !== null)
                    <div class="mh-record__refusal" data-testid="keyRefused"><x-refusal :refusal="$refused" /></div>
                @endif
                @if ($othersSaved)
                    <x-alert tone="info" data-testid="othersSaved">{{ $othersSaved }}</x-alert>
                @endif
                <x-record-section id="keySection" title="API key" card testid="sectionKey">
                    <fieldset @disabled(! $fieldsOpen) data-testid="keyFields">
                        @if ($stateWhyOff !== null)
                            <div class="form-hint mb-3" data-testid="keyStateLine">{{ $stateWhyOff }}</div>
                        @elseif ($saveWhyOff !== null)
                            <div class="form-hint mb-3" data-testid="keyNoPermission">{{ $saveWhyOff }}</div>
                        @else
                            <div class="form-hint mb-3" data-testid="keyFixedLine">Permissions cannot be changed: for other permissions, create a new key. Changing the networks may ask you to confirm it is you.</div>
                        @endif
                        <x-field id="keyName" field="name" label="Name" width="long" :value="old('name', $key->name)" :required="$fieldsOpen" maxlength="100" :error="$refused?->fields['name'] ?? null" />
                        @include('admin.keys.every', ['every' => old('heartbeatIntervalSeconds', $key->heartbeatIntervalSeconds ?? ''), 'refused' => $refused])
                        @include('admin.keys.networks', ['networks' => KeyNetworks::drawn(request(), $drawn), 'refused' => $refused, 'field' => 'ranges', 'disabled' => ! $fieldsOpen, 'why' => $saveWhyOff])
                    </fieldset>
                    <dl class="row mb-0" data-testid="keyFacts">
                        <dt class="col-5">Signs people in</dt>
                        <dd class="col-7" data-testid="keySignIn">
                            <x-admin.key-client :key="$key" :name="$clientName" none="No" />
                            @if ($key->firstParty)
                                <div class="text-secondary" data-testid="keySignInHint">The site that uses this key shows its own sign-in page and sees every password and code typed there. The app cannot be changed: for another app, create a new key.</div>
                            @endif
                        </dd>
                        <dt class="col-5">Created</dt>
                        <dd class="col-7">{{ $moments->show($key->createdAt) }}</dd>
                        <dt class="col-5">Created by</dt>
                        <dd class="col-7" data-testid="keyMaker">
                            @if ($maker !== null)
                                <x-person-link :id="$maker->id" :name="$maker->name" />
                            @else
                                Someone whose name you may not see
                            @endif
                        </dd>
                        <dt class="col-5">Last used</dt>
                        <dd class="col-7">{{ $moments->show($key->lastUsedAt) }}</dd>
                        <dt class="col-5">Expiration</dt>
                        <dd class="col-7">
                            {{ $moments->show($key->expiresAt, 'No expiration') }}
                            <div class="form-hint" data-testid="keyEndFixed">The expiration cannot be changed. To change it, create a new key and revoke this one.</div>
                        </dd>
                        <dt class="col-5">Key ID</dt>
                        <dd class="col-7"><code>{{ $key->publicId }}</code></dd>
                    </dl>
                </x-record-section>
            </form>
        </div>

        <x-record-section id="keyPermissionsSection" title="Permissions" card testid="keyPermissions">
            @if ($grid !== null)
                <x-permissions :grid="$grid" id="keyGiven" :mode="\App\Support\Admin\Permissions\PermissionsMode::Key" :given="$key->permissions" :unusable="$unusable" :aside="array_fill_keys($unusable, 'Not usable now')" testid="keyGivenPermissions" />
            @else
                <dl class="row mb-0">
                    <dt class="col-sm-4">Permissions given</dt>
                    <dd class="col-sm-8">{{ count($key->permissions) }}</dd>
                    <dt class="col-sm-4">Can use now</dt>
                    <dd class="col-sm-8" data-testid="keyPermissionsHeld">{{ $key->permissionsHeld === [] ? 'Nothing' : count($key->permissionsHeld) }}</dd>
                </dl>
            @endif
            <p class="form-hint mb-0 mt-2">A key can only do what the person who created it is still allowed to do. Its permissions cannot be changed: for other permissions, create a new key.</p>
        </x-record-section>

        <x-record-section id="keyUnusualSection" title="Unusual activity" card flush testid="keyUnusualUses">
            @if ($key->unusualUses === [])
                <x-empty testid="noUnusualUses">No unusual activity recently.</x-empty>
            @else
                <x-table label="The key's unusual activity" :headings="['What', 'IP address or day', 'When']">
                    @foreach ($key->unusualUses as $use)
                        @php
                            $what = match ($use->type) {
                                \App\ApiClient\UnusualKeyUse::NewAddress => 'Used from a new IP address',
                                \App\ApiClient\UnusualKeyUse::UnusualVolume => 'Used far more than usual',
                                default => Words::of($use->type),
                            };
                        @endphp
                        <tr>
                            <td>{{ $what }}</td>
                            <td>{{ $use->address ?? ($use->day === null ? '' : (\DateTimeImmutable::createFromFormat('!Y-m-d', $use->day) ?: null)?->format('D j M Y') ?? $use->day) }}</td>
                            <td>{{ $moments->show($use->at) }}</td>
                        </tr>
                    @endforeach
                </x-table>
                <div class="card-footer"><p class="form-hint mb-0">Check each one before you revoke the key. A new IP address or a busy day can be normal.</p></div>
            @endif
        </x-record-section>
    </div>
</x-layouts.admin>
