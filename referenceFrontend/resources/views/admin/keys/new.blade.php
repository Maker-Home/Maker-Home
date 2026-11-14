{{--
    The form that makes an integration key (App\Http\Controllers\Admin\Keys\ShowNewIntegrationKey): its
    name, its permissions from the catalogue, its end and how often it is expected to call. The mark of
    a first-party frontend ($mark, null where the catalogue does not hold it) stands apart, under the
    words that say such a key can sign people in, and is offered only beside the clients it may serve
    ($clients; $clientsRefused where the caller may not list them).
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@php
    $refused = app(\App\Services\Admin\AdminFeedback::class)->refusal();
    $refused = $refused instanceof \App\Support\Api\ShownRefusal ? $refused : null;
    $chosen = old('permissions', []);
    $chosen = is_array($chosen) ? $chosen : [];
@endphp
<x-layouts.admin title="New integration key">
    <div class="page-header d-print-none">
        <h1 class="page-title">New integration key</h1>
    </div>
    <x-admin.flash />
    <section class="card" aria-labelledby="newKeyTitle">
        <div class="card-header"><h2 class="card-title" id="newKeyTitle">The key</h2></div>
        <div class="card-body">
            <form method="post" action="{{ route('admin.keys.make') }}" novalidate data-testid="keyForm">
                @csrf
                <div class="mb-3">
                    <label class="form-label required" for="keyName">Name</label>
                    <input type="text" @class(['form-control', 'is-invalid' => $refused?->concerns('name')]) id="keyName" name="name" value="{{ old('name', '') }}" required maxlength="100" aria-describedby="keyNameHint keyNameError">
                    <div class="form-hint" id="keyNameHint">At most 100 characters.</div>
                    <x-admin.field-error field="name" id="keyNameError" />
                </div>
                <fieldset class="mb-3" aria-describedby="keyPermissionsHint keyPermissionsError">
                    <legend class="form-label required">Permissions</legend>
                    <div class="form-hint mb-2" id="keyPermissionsHint">Never more than you hold yourself. A key that reads personal data needs an end.</div>
                    @foreach ($permissions as $permission)
                        <label class="form-check">
                            <input class="form-check-input" type="checkbox" name="permissions[]" value="{{ $permission->key }}" @checked(in_array($permission->key, $chosen, true))>
                            <span class="form-check-label"><code>{{ $permission->key }}</code>: {{ $permission->meaning }}@if ($permission->readsPersonalData) <span class="badge bg-warning-lt">Reads personal data</span>@endif</span>
                        </label>
                    @endforeach
                    <x-admin.field-error field="permissions" id="keyPermissionsError" />
                </fieldset>
                @if ($mark !== null)
                    <fieldset class="mb-3" aria-describedby="keyMarkWarning keyClientError" data-testid="keyMark">
                        <legend class="form-label">Signing people in</legend>
                        <div class="alert alert-warning" role="note" id="keyMarkWarning" data-testid="keyMarkWarning">
                            A key with this can sign people in. The frontend that holds it shows its own sign-in pages and sees every password, code and link people type there, to sign in, to confirm it is them or to change how they sign in. Give it only to a frontend you run yourself, for the one client it serves, beside stating the caller's address and nothing else.
                        </div>
                        @if ($clients !== [])
                            <label class="form-check">
                                <input class="form-check-input" type="checkbox" name="permissions[]" value="{{ $mark->key }}" @checked(in_array($mark->key, $chosen, true))>
                                <span class="form-check-label"><code>{{ $mark->key }}</code>: {{ $mark->meaning }}</span>
                            </label>
                            <label class="form-label mt-2" for="keyClient">The client it serves</label>
                            <select @class(['form-select', 'is-invalid' => $refused?->concerns('clientId')]) id="keyClient" name="clientId" aria-describedby="keyClientHint keyClientError">
                                <option value="" @selected(old('clientId', '') === '')>None: this key signs nobody in</option>
                                @foreach ($clients as $client)
                                    <option value="{{ $client->id }}" @selected(old('clientId', '') === $client->id)>{{ $client->name }}</option>
                                @endforeach
                            </select>
                            <div class="form-hint" id="keyClientHint">Choose a client only with the permission above. The key serves that client alone, for good: removing the client revokes the key.</div>
                            <x-admin.field-error field="clientId" id="keyClientError" />
                        @elseif ($clientsRefused)
                            <p class="mb-0" data-testid="keyMarkNoClients">You may not see the registered clients, so a key that signs people in cannot be made here. A system admin can make one.</p>
                        @else
                            <p class="mb-0" data-testid="keyMarkNoClients">No client is registered, and a key that signs people in serves one. <a href="{{ route('admin.clients.new') }}">Register the frontend as a client</a> first, then come back to make its key.</p>
                        @endif
                    </fieldset>
                @endif
                <div class="mb-3">
                    <label class="form-label" for="keyEndsAt">Ends</label>
                    <input type="datetime-local" @class(['form-control', 'is-invalid' => $refused?->concerns('endsAt')]) id="keyEndsAt" name="endsAt" value="{{ old('endsAt', '') }}" aria-describedby="keyEndsAtHint keyEndsAtError">
                    <div class="form-hint" id="keyEndsAtHint">Leave it empty for a key with no end. Times are in {{ $moments->zone()->getName() }}.</div>
                    <x-admin.field-error field="endsAt" id="keyEndsAtError" />
                </div>
                <div class="mb-3">
                    <label class="form-label" for="keyEvery">Expected to call at least every (seconds)</label>
                    <input type="number" min="60" max="31536000" step="1" inputmode="numeric" @class(['form-control', 'is-invalid' => $refused?->concerns('expectedEverySeconds')]) id="keyEvery" name="expectedEverySeconds" value="{{ old('expectedEverySeconds', '') }}" aria-describedby="keyEveryHint keyEveryError">
                    <div class="form-hint" id="keyEveryHint">At least 60 and at most 31536000, a year. Leave it empty for a key that is not expected to call regularly.</div>
                    <x-admin.field-error field="expectedEverySeconds" id="keyEveryError" />
                </div>
                <p class="form-hint">Making a key asks you to prove it is you again. The key is shown once, on the next page.</p>
                <button type="submit" class="btn btn-primary">Make the key</button>
            </form>
        </div>
    </section>
</x-layouts.admin>
