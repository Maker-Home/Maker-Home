{{--
    Giving a person a role (App\Http\Controllers\Admin\Roles\ShowGiveRole, PRM-4, PRM-6, PRM-7, D126): $roles,
    the roles the API offers, $areas, the areas it may be limited to drawn as their tree, $personId, and
    $name, the person's name where the caller may read it. It is
    a form's own page (<x-modal-page>): the person's roles open it in a modal, and it is a page of its own
    with script off. A refusal comes back here, drawn in the server's words with what was typed.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@php
    $refused = app(\App\Services\Admin\AdminFeedback::class)->refusal();
@endphp
<x-layouts.admin title="Give a role" width="reading">
    <x-modal-page title="Give a role" id="giveRole" testid="giveRoleForm" save="Give the role"
                  :back="route('admin.roles.person', ['personId' => $personId])"
                  :action="route('admin.roles.give', ['personId' => $personId])"
                  :refusal="$refused">
        @if ($name !== null)
            <x-slot:line>For {{ $name }}</x-slot:line>
        @endif
        <div class="mb-3">
            <label class="form-label required" for="giveRoleId">Role</label>
            <select @class(['form-select', 'is-invalid' => $refused?->concerns('roleId')]) id="giveRoleId" name="roleId" required aria-describedby="giveRoleIdError">
                <option value="">Choose a role</option>
                @foreach ($roles as $role)
                    <option value="{{ $role->id }}" @selected(old('roleId') === $role->id)>{{ $role->name }}</option>
                @endforeach
            </select>
            <x-admin.field-error field="roleId" id="giveRoleIdError" />
        </div>
        <div class="mb-3">
            <label class="form-label" for="giveLimit">Limited to</label>
            <select @class(['form-select', 'is-invalid' => $refused?->concerns('limit.recordId')]) id="giveLimit" name="limitAreaId" aria-describedby="giveLimitHint giveLimitError">
                <option value="">Everything</option>
                @include('admin.places.areaOptions', ['rows' => $areas, 'chosen' => (string) old('limitAreaId', '')])
            </select>
            <div class="form-hint" id="giveLimitHint">It reaches that area and everything inside it.</div>
            <x-admin.field-error field="limit.recordId" id="giveLimitError" />
        </div>
        <div class="mb-3">
            <label class="form-label" for="giveEndsAt">Ends</label>
            <input type="datetime-local" @class(['form-control', 'is-invalid' => $refused?->concerns('endsAt')]) id="giveEndsAt" name="endsAt" value="{{ old('endsAt', '') }}" aria-describedby="giveEndsAtHint giveEndsAtError">
            <div class="form-hint" id="giveEndsAtHint">Leave empty for no end date. Times are in {{ $moments->zone()->getName() }}.</div>
            <x-admin.field-error field="endsAt" id="giveEndsAtError" />
        </div>
        <p class="form-hint mb-0">You may be asked to confirm it is you. The role starts working once the person has set up a second factor: an authenticator app, a passkey or a security key.</p>
    </x-modal-page>
</x-layouts.admin>
