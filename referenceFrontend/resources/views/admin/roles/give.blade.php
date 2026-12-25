{{--
    The form that gives a person a role (PRM-4, PRM-5, PRM-6, PRM-7), a page of its own that the person's
    roles open in a modal. The person's name is drawn where the caller may read it, and a refusal comes back
    here in the server's words with what was typed. The form carries $idempotencyKey, so a second press gives
    the role once.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@php
    $refused = app(\App\Services\Admin\AdminFeedback::class)->refusal();
    $limitChosen = old(\App\Support\Admin\Roles\LimitChoice::FIELD, '');
@endphp
<x-layouts.admin title="Give a role" width="reading">
    <x-modal-page operation="grantRole" title="Give a role" id="grantRole" testid="giveRoleForm" save="Give the role"
                  :back="route('admin.roles.person', ['personId' => $personId])"
                  :action="route('admin.roles.give', ['personId' => $personId])"
                  :refusal="$refused">
        @if ($name !== null)
            <x-slot:line>For {{ $name }}</x-slot:line>
        @endif
        <input type="hidden" name="{{ \App\Support\Admin\IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <x-field field="roleId" id="giveRoleId" label="Role" type="select" required :error="$refused?->fields['roleId'] ?? null">
            <option value="">Choose a role</option>
            @foreach ($roles as $role)
                <option value="{{ $role->id }}" @selected(old('roleId') === $role->id)>{{ $role->name }}</option>
            @endforeach
        </x-field>
        @include('admin.roles.limitField', ['choices' => $limits, 'chosen' => is_string($limitChosen) ? $limitChosen : '', 'current' => null, 'fieldId' => 'giveLimit', 'refused' => $refused])
        <x-field field="endsAt" id="giveEndsAt" label="Ends" type="datetime-local" width="medium" :value="old('endsAt', '')" :hint="'Leave empty for no end date. Times are in '.$moments->zone()->getName().'.'" :error="$refused?->fields['endsAt'] ?? null" />
        <p class="form-hint mb-0">You may be asked to confirm it is you. The role starts working once the person has set up a second factor: an authenticator app, a passkey or a security key.</p>
    </x-modal-page>
</x-layouts.admin>
