{{--
    The form that makes an integration key (App\Http\Controllers\Admin\Keys\ShowNewIntegrationKey): its
    name, its permissions from the catalogue, its end and how often it is expected to call.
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
