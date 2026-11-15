{{--
    One integration key (App\Http\Controllers\Admin\Keys\ShowIntegrationKey): how it stands, what it was
    given and what it holds now, whether it has outlived its maker or reads personal data, who made it
    ($maker, the key's madeBy, null where the API does not let the caller see their name), its recent
    unusual uses, the form that changes it and replacing it, offered only while it works, and revoking it
    while it is not revoked, behind dialogs that say what happens. Where the key is this site's own
    ($ownKey), the page and both dialogs say what stops. A key that signs people in says so, with the
    client it serves ($clientName, null where the caller may not list it), and where it is this site's own
    the revoke dialog names the command that makes its replacement for that client.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@php
    $refused = app(\App\Services\Admin\AdminFeedback::class)->refusal();
    $refused = $refused instanceof \App\Support\Api\ShownRefusal ? $refused : null;
    $working = $key->state === \App\ApiClient\IntegrationKeyState::Working;
@endphp
<x-layouts.admin :title="$key->name">
    <div class="page-header d-print-none">
        <div class="row align-items-center g-2">
            <div class="col">
                <h1 class="page-title">{{ $key->name }}</h1>
                <p class="text-secondary mb-0"><code>{{ $key->publicId }}</code></p>
            </div>
            @if ($key->revokedAt === null)
                <div class="col-auto">
                    <div class="btn-list">
                        @if ($working)
                            <button type="button" class="btn btn-outline-primary" data-bs-toggle="modal" data-bs-target="#replaceKey">Replace the key</button>
                        @endif
                        <button type="button" class="btn btn-outline-danger" data-bs-toggle="modal" data-bs-target="#revokeKey">Revoke the key</button>
                    </div>
                </div>
            @endif
        </div>
    </div>
    <x-admin.flash />
    @if ($ownKey)
        <div class="alert alert-warning" role="note" data-testid="ownKey">This is this site's own key, which it sends on every call to the member system. Replacing or revoking it stops every page of this site at once.</div>
    @endif
    <div class="row row-cards">
        <div class="col-12 col-lg-6">
            <section class="card" aria-labelledby="keyFactsTitle" data-testid="keyFacts">
                <div class="card-header"><h2 class="card-title" id="keyFactsTitle">What it is</h2></div>
                <div class="card-body">
                    <dl class="row mb-0">
                        <dt class="col-5">Made</dt><dd class="col-7">{{ $moments->show($key->createdAt) }}</dd>
                        <dt class="col-5">Last called</dt><dd class="col-7">{{ $moments->show($key->lastCalledAt) }}</dd>
                        <dt class="col-5">Ends</dt>
                        <dd class="col-7">
                            {{ $moments->show($key->endsAt, 'No end') }}
                            <div class="text-secondary" data-testid="keyEndFixed">A key's end is set when it is made. A key that needs another end is a new key: make one and revoke this one.</div>
                        </dd>
                        <dt class="col-5">Made by</dt>
                        <dd class="col-7" data-testid="keyMaker">
                            @if ($maker !== null)
                                <a href="{{ route('admin.people.show', ['personId' => $maker->id]) }}">{{ $maker->name }}</a>
                            @else
                                Someone whose name you may not see
                            @endif
                            <div class="text-secondary">A key given chosen permissions holds only what its maker still holds.</div>
                        </dd>
                        <dt class="col-5">State</dt>
                        <dd class="col-7">
                            <x-admin.key-state :key="$key" :since="true" />
                            @if ($key->state === \App\ApiClient\IntegrationKeyState::Ended)
                                <div class="text-secondary" data-testid="keyEndedHint">A key past its end is not replaced: make a new key in its place.</div>
                            @endif
                            @if ($key->outlivesMaker)
                                <span class="badge bg-danger-lt" data-testid="keyOutlivesMaker">Outlived its maker</span>
                            @endif
                            @if ($key->readsPersonalData)
                                <span class="badge bg-warning-lt" data-testid="keyReadsPersonalData">Reads personal data</span>
                            @endif
                        </dd>
                        <dt class="col-5">Signs people in</dt>
                        <dd class="col-7" data-testid="keySignIn">
                            <x-admin.key-client :key="$key" :name="$clientName" none="No" />
                            @if ($key->firstParty)
                                <div class="text-secondary" data-testid="keySignInHint">The frontend that holds this key shows its own sign-in pages and sees every password, code and link typed there. A key's client is set when it is made: a key for another client is a new key.</div>
                            @endif
                        </dd>
                        <dt class="col-5">Permissions</dt>
                        <dd class="col-7">
                            <ul class="list-unstyled mb-0">
                                @foreach ($key->permissions as $permission)
                                    <li><code>{{ $permission }}</code></li>
                                @endforeach
                            </ul>
                        </dd>
                        <dt class="col-5">Holds now</dt>
                        <dd class="col-7" data-testid="keyPermissionsHeld">
                            @if ($key->permissionsHeld === [])
                                Nothing
                            @else
                                <ul class="list-unstyled mb-0">
                                    @foreach ($key->permissionsHeld as $permission)
                                        <li><code>{{ $permission }}</code></li>
                                    @endforeach
                                </ul>
                            @endif
                        </dd>
                    </dl>
                </div>
            </section>
        </div>
        <div class="col-12 col-lg-6">
            <section class="card" aria-labelledby="unusualUsesTitle" data-testid="keyUnusualUses">
                <div class="card-header"><h2 class="card-title" id="unusualUsesTitle">Unusual uses</h2></div>
                <div class="table-responsive" tabindex="0" role="region" aria-label="The key's unusual uses, which scroll sideways on a narrow screen">
                    <table class="table card-table table-vcenter">
                        <thead>
                            <tr><th scope="col">What</th><th scope="col">Where or which day</th><th scope="col">When</th></tr>
                        </thead>
                        <tbody>
                            @forelse ($key->unusualUses as $use)
                                @php
                                    $what = match ($use->kind) {
                                        \App\ApiClient\UnusualKeyUse::NewAddress => 'Called from a new address',
                                        \App\ApiClient\UnusualKeyUse::UnusualVolume => 'Far more calls than on its usual days',
                                        default => $use->kind,
                                    };
                                @endphp
                                <tr>
                                    <td>{{ $what }}</td>
                                    <td>{{ $use->address ?? ($use->day === null ? '' : $use->day.', a UTC day') }}</td>
                                    <td>{{ $moments->show($use->at) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="3">No unusual use of this key was counted lately.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <div class="card-footer"><p class="form-hint mb-0">Judge each before revoking the key: a new address or a busy day may be the key's own work.</p></div>
            </section>
        </div>
        @if ($working)
            <div class="col-12 col-lg-6">
                <section class="card" aria-labelledby="changeKeyTitle">
                    <div class="card-header"><h2 class="card-title" id="changeKeyTitle">Change it</h2></div>
                    <div class="card-body">
                        <form method="post" action="{{ route('admin.keys.change', ['integrationKeyId' => $key->id]) }}" novalidate data-testid="changeKeyForm">
                            @csrf
                            @method('PATCH')
                            <div class="mb-3">
                                <label class="form-label required" for="keyName">Name</label>
                                <input type="text" @class(['form-control', 'is-invalid' => $refused?->concerns('name')]) id="keyName" name="name" value="{{ old('name', $key->name) }}" required maxlength="100" aria-describedby="keyNameHint keyNameError">
                                <div class="form-hint" id="keyNameHint">At most 100 characters.</div>
                                <x-admin.field-error field="name" id="keyNameError" />
                            </div>
                            <div class="mb-3">
                                <label class="form-label" for="keyEvery">Expected to call at least every (seconds)</label>
                                <input type="number" min="60" max="31536000" step="1" inputmode="numeric" @class(['form-control', 'is-invalid' => $refused?->concerns('expectedEverySeconds')]) id="keyEvery" name="expectedEverySeconds" value="{{ old('expectedEverySeconds', $key->expectedEverySeconds ?? '') }}" aria-describedby="keyEveryHint keyEveryError">
                                <div class="form-hint" id="keyEveryHint">At least 60 and at most 31536000, a year. Leave it empty for a key that is not expected to call regularly. Its permissions are not changed: a key with others is a new key.</div>
                                <x-admin.field-error field="expectedEverySeconds" id="keyEveryError" />
                            </div>
                            <button type="submit" class="btn btn-primary">Save the key</button>
                        </form>
                    </div>
                </section>
            </div>
        @endif
    </div>

    @if ($key->revokedAt === null)
        <div class="modal modal-blur fade" id="revokeKey" tabindex="-1" aria-labelledby="revokeKeyTitle" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered" role="document">
                <div class="modal-content">
                    <form method="post" action="{{ route('admin.keys.revoke', ['integrationKeyId' => $key->id]) }}">
                        @csrf
                        @method('DELETE')
                        <div class="modal-header">
                            <h2 class="modal-title h3" id="revokeKeyTitle">Revoke {{ $key->name }}?</h2>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <p @class(['mb-0' => ! $ownKey])>The key stops working at once, for good. It stays listed as revoked. You may be asked to prove it is you again.</p>
                            @if ($ownKey && $key->firstParty && $key->clientId !== null)
                                <p class="text-danger mb-0" data-testid="ownKeyRevokeWarning">This is this site's own key, and nobody can sign in to this site without it. Revoking it stops every page of this site at once, for you and everyone else, and the site stays down until a system admin runs <code>mh client add-key --client={{ $key->clientId }} --for=&lt;their person id&gt; --own-sign-in-pages</code> on the server and puts the new key into this site's environment.</p>
                            @elseif ($ownKey)
                                <p class="text-danger mb-0" data-testid="ownKeyRevokeWarning">This is this site's own key. Revoking it stops every page of this site at once, for you and everyone else, and the site stays down until a system admin runs <code>mh client add-key</code> on the server for this site's client, which makes a key that signs people in here, and puts the new key into this site's environment.</p>
                            @endif
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Keep it</button>
                            <button type="submit" class="btn btn-danger">Revoke</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    @endif
    @if ($working)
        <div class="modal modal-blur fade" id="replaceKey" tabindex="-1" aria-labelledby="replaceKeyTitle" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered" role="document">
                <div class="modal-content">
                    <form method="post" action="{{ route('admin.keys.replace', ['integrationKeyId' => $key->id]) }}">
                        @csrf
                        <div class="modal-header">
                            <h2 class="modal-title h3" id="replaceKeyTitle">Replace {{ $key->name }}?</h2>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <p @class(['mb-0' => ! $ownKey])>The key gets a new value, shown once on the next page. The old value stops working at once. You will be asked to prove it is you again.</p>
                            @if ($ownKey)
                                <p class="text-danger mb-0" data-testid="ownKeyReplaceWarning">This is this site's own key. Its old value stops working at once, so every page of this site fails until the new value is put into this site's environment, as <code>MH_FRONTEND_KEY</code>, and the site is started again. Copy the new value from the next page before you leave it.</p>
                            @endif
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Keep it</button>
                            <button type="submit" class="btn btn-primary">Replace</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    @endif
</x-layouts.admin>
