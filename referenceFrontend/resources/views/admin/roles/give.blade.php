{{--
    Giving a person a role (App\Http\Controllers\Admin\Roles\ShowGiveRole, PRM-4, PRM-5, PRM-6, PRM-7, D126):
    $roles, the roles the API offers, $limits, the areas, programs and mailing lists it may be limited to
    (admin.roles.limitField), $personId, and $name, the person's name where the caller may read it. It is
    a form's own page (<x-modal-page>): the person's roles open it in a modal, and it is a page of its own
    with script off. A refusal comes back here, drawn in the server's words with what was typed.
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
