{{--
    One integration key (App\Http\Controllers\Admin\Keys\ShowIntegrationKey). Its actions lead, in the
    page's header: Edit, which opens the key's form in a modal, and Replace, while the key works; Revoke,
    while it is not revoked. Each is drawn disabled, with the kit's sentence, where $mayManage says the
    person lacks the permission to manage keys. Replace and Revoke are
    "are you sure" boxes (<x-confirm-action>) that say what happens, and the dialog that confirms it is you
    follows where the server asks it. Edit's save and Revoke redraw the head and what the key is in place
    (ShowIntegrationKey::PARTS); Replace is a page of its own, so a replaced key's new value is shown on the
    whole page that answers, never in a box or a part.

    Beside the main column stands what the key is: how it stands, whether it signs people in and for which
    client ($clientName, null where the caller may not list it), who made it ($maker, the key's madeBy,
    null where the API does not let the caller see their name), when it last called and when it ends. The
    main column holds what it was given in the permissions component, read only and with no Advanced
    ($grid): filled where given, amber where given and not usable now ($unusable), with "Not usable now" at
    the right of such a permission; where the catalogue could not be read ($grid null), how many it was
    given and can use now. Then its recent unusual activity. Where the key
    is this site's own ($ownKey), the page and both boxes say what stops, and say that a system admin must
    act on the server. A key tied to a piece of hardware says "Key of" the hardware's name, with a link to
    the Hardware page, and is changed, replaced and revoked here as any key. What it is lists the networks
    it may be used from (App\Support\Admin\KeyNetworks).
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@use('App\Support\Admin\Words')
@php
    $working = $key->state === \App\ApiClient\IntegrationKeyState::Working;
    $live = $key->revokedAt === null;
@endphp
<x-layouts.admin :title="$key->name">
    <x-slot:scripts>
        <script src="/assets/permissions.js?v={{ (int) filemtime(public_path('assets/permissions.js')) }}" defer></script>
    </x-slot:scripts>
    <div id="keyHead" data-mh-part>
        <x-page-header :title="$key->name" :back="route('admin.keys.index')" back-label="API keys">
            <x-slot:actions>
                @if ($live)
                    @if ($working)
                        <x-permitted-action operation="changeIntegrationKey" label="Edit" testid="changeKey">
                            <a class="btn btn-outline-primary" href="{{ route('admin.keys.edit', ['integrationKeyId' => $key->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Keys\ShowIntegrationKey::PARTS }}" data-testid="changeKey">Edit</a>
                        </x-permitted-action>
                        <x-permitted-action operation="replaceIntegrationKey" label="Replace the key" testid="replaceKey">
                            <x-confirm-action id="replaceKey" testid="replaceKey" label="Replace the key" :title="'Replace '.$key->name.'?'" confirm="Replace" tone="primary" page
                                              :action="route('admin.keys.replace', ['integrationKeyId' => $key->id])">
                                <p>The key gets a new value, shown once on the next page. The old value stops working immediately. You may be asked to confirm it is you.</p>
                                <p @class(['mb-0' => ! $ownKey]) data-testid="replaceKeyWords">A key can do whatever its permissions allow, payments included, except make tokens or keys. You can give it only permissions you have.</p>
                                @if ($ownKey)
                                    <p class="text-danger mb-0" data-testid="ownKeyReplaceWarning">This is the key this site itself uses. The old value stops working immediately, so every page of this site fails until a system admin gives the site the new value and restarts it. Copy the new value from the next page before you leave it. The install guide says how.</p>
                                @endif
                            </x-confirm-action>
                        </x-permitted-action>
                    @endif
                    <x-permitted-action operation="revokeIntegrationKey" label="Revoke the key" testid="revokeKey">
                        <x-confirm-action id="revokeKey" testid="revokeKey" label="Revoke the key" :title="'Revoke '.$key->name.'?'" confirm="Revoke" method="delete" :target="\App\Http\Controllers\Admin\Keys\ShowIntegrationKey::PARTS"
                                          :action="route('admin.keys.revoke', ['integrationKeyId' => $key->id])"
                                          :etag="\App\Support\Admin\RecordTags::forForm(request(), null, $key->etag)">
                            <p @class(['mb-0' => ! $ownKey])>The key stops working immediately, for good. It stays in the list as revoked. You may be asked to confirm it is you.</p>
                            @if ($ownKey && $key->firstParty && $key->clientId !== null)
                                <p class="text-danger mb-0" data-testid="ownKeyRevokeWarning">This is the key this site itself uses, and nobody can sign in to this site without it. Revoking it stops every page of this site immediately, for you and everyone else. The site stays down until a system admin creates a new key for it on the server. The install guide says how.</p>
                            @elseif ($ownKey)
                                <p class="text-danger mb-0" data-testid="ownKeyRevokeWarning">This is the key this site itself uses. Revoking it stops every page of this site immediately, for you and everyone else. The site stays down until a system admin creates a new key for it on the server. The install guide says how.</p>
                            @endif
                        </x-confirm-action>
                    </x-permitted-action>
                @endif
            </x-slot:actions>
        </x-page-header>
    </div>
    <x-admin.flash />
    @if ($key->hardware !== null)
        <p data-testid="keyForHardware">Key of <a href="{{ route('admin.hardware.index') }}">{{ $key->hardware->name }}</a></p>
    @endif
    @if ($ownKey)
        <div class="alert alert-warning" role="note" data-testid="ownKey">This is the key this site itself uses to reach the server. Replacing or revoking it stops every page of this site immediately.</div>
    @endif
    <x-split>
        <x-slot:side>
            <x-card title="What it is" id="keyFactsTitle" part="keyFacts" testid="keyFacts">
                <dl class="row mb-0">
                    <dt class="col-5">Status</dt>
                    <dd class="col-7">
                        <x-admin.key-state :key="$key" :since="true" />
                        @if ($key->outlivesMaker)
                            <span class="badge bg-danger-lt" data-testid="keyOutlivesMaker">Maker can no longer back it</span>
                        @endif
                        @if ($key->readsPersonalData)
                            <span class="badge bg-warning-lt" data-testid="keyReadsPersonalData">Can see personal data</span>
                        @endif
                        @if ($key->state === \App\ApiClient\IntegrationKeyState::Ended)
                            <div class="form-hint" data-testid="keyEndedHint">This key has expired and cannot be replaced. Create a new key instead.</div>
                        @endif
                    </dd>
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
                            <a href="{{ route('admin.people.show', ['personId' => $maker->id]) }}">{{ $maker->name }}</a>
                        @else
                            Someone whose name you may not see
                        @endif
                    </dd>
                    <dt class="col-5">Last used</dt>
                    <dd class="col-7">{{ $moments->show($key->lastUsedAt) }}</dd>
                    <dt class="col-5">Warn if not used for</dt>
                    <dd class="col-7" data-testid="keyEvery">{{ $key->heartbeatIntervalSeconds === null ? 'No warning' : $key->heartbeatIntervalSeconds.' seconds' }}</dd>
                    <dt class="col-5">Expiration</dt>
                    <dd class="col-7">
                        {{ $moments->show($key->expiresAt, 'No expiration') }}
                        <div class="form-hint" data-testid="keyEndFixed">The expiration cannot be changed. To change it, create a new key and revoke this one.</div>
                    </dd>
                    <dt class="col-5">Allowed networks</dt>
                    <dd class="col-7" data-testid="keyNetworks">{{ \App\Support\Admin\KeyNetworks::of($key->allowedNetworks)->words() }}</dd>
                    <dt class="col-5">Key ID</dt>
                    <dd class="col-7"><code>{{ $key->publicId }}</code></dd>
                </dl>
            </x-card>
        </x-slot:side>
        <x-card title="Permissions" id="keyPermissionsTitle" testid="keyPermissions">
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
            <p class="form-hint mb-0 mt-2">A key can only do what the person who created it is still allowed to do.</p>
        </x-card>
        <x-card title="Unusual activity" id="unusualUsesTitle" flush testid="keyUnusualUses">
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
        </x-card>
    </x-split>
</x-layouts.admin>
