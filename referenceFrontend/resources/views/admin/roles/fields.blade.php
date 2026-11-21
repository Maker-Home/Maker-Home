{{--
    The fields of a role, for a new role and for changing one (docs/design.md PRM-3): its name, a level
    in each area as plain choices, and the extra permissions, given one by one, offered from the
    catalogue. A field the API refused is marked on its field, and what was typed comes back: a sent form
    with no permission ticked comes back with none, and the role's own list is shown only on a first view.
    A role with the global admin permission has all permissions (RoleForm::hasAllPermissions), so the
    page says so, and offers only its name and the global admin permission itself: its levels and its
    other extra permissions are sent as stored, since changing them would not narrow it. The levels and
    the extra permissions are the partial both a role and a certification draw (admin.roles.levels).
    Included with $role (null for a new one) and $apart.
--}}
@use('App\ApiClient\PermissionKey')
@use('App\Support\Admin\Roles\RoleForm')
@php
    $refused = app(\App\Services\Admin\AdminFeedback::class)->refusal();
    $carried = old('name') !== null ? old('permissionsApart', []) : ($role?->permissionsApart ?? []);
    $carried = is_array($carried) ? $carried : [];
    $all = $role !== null && RoleForm::hasAllPermissions($role->permissionsApart);
@endphp
<div class="mb-3">
    <label class="form-label required" for="roleName">Name</label>
    <input type="text" @class(['form-control', 'is-invalid' => $refused?->concerns('name')]) id="roleName" name="name" value="{{ old('name', $role?->name ?? '') }}" required maxlength="100" aria-describedby="roleNameHint roleNameError">
    <div class="form-hint" id="roleNameHint">At most 100 characters.</div>
    <x-admin.field-error field="name" id="roleNameError" />
</div>
@if ($all)
    <p data-testid="roleHasAll">This role has all permissions, including any added later, because it has the global admin permission. Its levels cannot be changed.</p>
@endif
@include('admin.roles.levels', [
    'levels' => $role?->levels,
    'carried' => $carried,
    'apart' => $apart,
    'hint' => $all ? 'Without the global admin permission, the role has only its levels and its other extra permissions.' : 'No level gives these. Tick each one the role should have.',
    'levelsFixed' => $all,
    'offered' => $all ? [PermissionKey::SystemGlobalAdmin->value] : null,
    'kept' => $all ? $role->permissionsApart : [],
])
