{{--
    The fields of a role, for a new role and for changing one (docs/design.md PRM-3): its name, then its
    permissions in the permissions component (<x-permissions>), a tick box form whose every input is a
    single permission, sent under `permissions[]`, with Advanced, and at the right of each opened
    permission a chip for each other role that holds it ($chips). All permissions sits above the cards; a
    role with it reads All on every card. A field the API refused is marked on its field, and what was
    ticked comes back: a sent form with nothing ticked comes back with nothing, and the role's own list is
    shown only on a first view. Under them, Needs: a tick for each certification in use ($needChoices, each
    name by its id), with a mark that the ticks were drawn (App\Support\Admin\Roles\RoleNeeds); where the
    certifications could not be read, their refusal in place of the ticks, and the role keeps what it
    needs. Included with $role (null for a new one), $grid, $chips and $needChoices.
--}}
@use('App\Support\Admin\Roles\RoleForm')
@use('App\Support\Admin\Roles\RoleNeeds')
@php
    $refused = app(\App\Services\Admin\AdminFeedback::class)->refusal();
    $given = old('name') !== null ? old(RoleForm::PERMISSIONS, []) : ($role?->permissions ?? []);
    $given = is_array($given) ? array_values(array_filter($given, is_string(...))) : [];
    $needed = old('name') !== null ? old(RoleNeeds::FIELD, []) : array_map(static fn (\App\ApiClient\NeededCertification $one): string => $one->certificationId, $role?->needsCertifications ?? []);
    $needed = is_array($needed) ? $needed : [];
    $needsFault = RoleNeeds::fault($refused);
@endphp
<div class="mb-3">
    <label class="form-label required" for="roleName">Name</label>
    <input type="text" @class(['form-control', 'is-invalid' => $refused?->concerns('name')]) id="roleName" name="name" value="{{ old('name', $role?->name ?? '') }}" required maxlength="100" aria-describedby="roleNameHint roleNameError">
    <div class="form-hint" id="roleNameHint">At most 100 characters.</div>
    <x-admin.field-error field="name" id="roleNameError" />
</div>
<div class="mb-3">
    <x-permissions :grid="$grid" id="rolePermissions" :given="$given" :aside="$chips" :advanced="true" :name="RoleForm::PERMISSIONS" testid="rolePermissions" />
    <x-admin.field-error :field="RoleForm::PERMISSIONS" id="rolePermissionsError" />
</div>
<fieldset class="mb-3" aria-describedby="needsCertificationsHint needsCertificationsError" data-testid="roleNeeds">
    <legend class="form-label">Needs</legend>
    <div class="form-hint mb-2" id="needsCertificationsHint">A holder's role works only while each certification ticked counts for them.</div>
    @if ($needChoices instanceof \App\Support\Api\ShownRefusal)
        <x-refusal :refusal="$needChoices" />
    @else
        <input type="hidden" name="{{ RoleNeeds::DRAWN }}" value="1">
        @forelse ($needChoices as $certificationId => $certificationName)
            <label class="form-check">
                <input class="form-check-input" type="checkbox" name="{{ RoleNeeds::FIELD }}[]" value="{{ $certificationId }}" @checked(in_array($certificationId, $needed, true))>
                <span class="form-check-label">{{ $certificationName }}</span>
            </label>
        @empty
            <p class="text-secondary mb-0">There are no certifications.</p>
        @endforelse
    @endif
    @if ($needsFault !== null)
        <div class="invalid-feedback d-block" id="needsCertificationsError">{{ $needsFault }}</div>
    @endif
</fieldset>
