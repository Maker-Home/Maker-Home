{{--
    One integration key (App\Http\Controllers\Admin\Keys\ShowIntegrationKey): how it stands, what it was
    given and what it holds now, whether it has outlived its maker or reads personal data, who made it
    ($maker, the key's madeBy, null where the API does not let the caller see their name), the form that changes it, and revoking
    and replacing it behind dialogs that say what happens.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@php
    $refused = app(\App\Services\Admin\AdminFeedback::class)->refusal();
    $refused = $refused instanceof \App\Support\Api\ShownRefusal ? $refused : null;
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
                        <button type="button" class="btn btn-outline-primary" data-bs-toggle="modal" data-bs-target="#replaceKey">Replace the key</button>
                        <button type="button" class="btn btn-outline-danger" data-bs-toggle="modal" data-bs-target="#revokeKey">Revoke the key</button>
                    </div>
                </div>
            @endif
        </div>
    </div>
    <x-admin.flash />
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
                            @if ($key->outlivesMaker)
                                <span class="badge bg-danger-lt" data-testid="keyOutlivesMaker">Outlived its maker</span>
                            @endif
                            @if ($key->readsPersonalData)
                                <span class="badge bg-warning-lt" data-testid="keyReadsPersonalData">Reads personal data</span>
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
        @if ($key->revokedAt === null)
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
                        <div class="modal-body">The key stops working at once, for good. It stays listed as revoked. You may be asked to prove it is you again.</div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Keep it</button>
                            <button type="submit" class="btn btn-danger">Revoke</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
        <div class="modal modal-blur fade" id="replaceKey" tabindex="-1" aria-labelledby="replaceKeyTitle" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered" role="document">
                <div class="modal-content">
                    <form method="post" action="{{ route('admin.keys.replace', ['integrationKeyId' => $key->id]) }}">
                        @csrf
                        <div class="modal-header">
                            <h2 class="modal-title h3" id="replaceKeyTitle">Replace {{ $key->name }}?</h2>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">The key gets a new value, shown once on the next page. The old value stops working at once. You will be asked to prove it is you again.</div>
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
