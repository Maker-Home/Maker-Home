{{--
    The fields of a role, for a new role and for changing one (docs/design.md PRM-3): its name, a level
    in each area as plain choices, and the extra permissions, given one by one, offered from the
    catalogue. A field the API refused is marked on its field, and what was typed comes back: a sent form
    with no permission ticked comes back with none, and the role's own list is shown only on a first view.
    Included with $role (null for a new one) and $apart.
--}}
@use('App\ApiClient\Area')
@use('App\ApiClient\Level')
@use('App\Support\Admin\Roles\RoleForm')
@php
    $refused = app(\App\Services\Admin\AdminFeedback::class)->refusal();
    $carried = old('name') !== null ? old('permissionsApart', []) : ($role?->permissionsApart ?? []);
    $carried = is_array($carried) ? $carried : [];
    $levels = [];
    foreach (Level::cases() as $level) {
        $levels[$level->value] = ucfirst($level->value);
    }
@endphp
<div class="mb-3">
    <label class="form-label required" for="roleName">Name</label>
    <input type="text" @class(['form-control', 'is-invalid' => $refused?->concerns('name')]) id="roleName" name="name" value="{{ old('name', $role?->name ?? '') }}" required maxlength="100" aria-describedby="roleNameHint roleNameError">
    <div class="form-hint" id="roleNameHint">At most 100 characters.</div>
    <x-admin.field-error field="name" id="roleNameError" />
</div>
<fieldset class="mb-3" data-testid="roleLevels">
    <legend class="form-label">Level in each area</legend>
    <div class="row g-3">
        @foreach (Area::cases() as $area)
            @php($current = old('levels.'.$area->value, $role === null ? 'none' : RoleForm::levelIn($role->levels, $area)))
            <div class="col-12 col-md-6">
                <x-choices :name="'levels['.$area->value.']'" :id="'level-'.$area->value" :label="ucfirst($area->value)" :choices="$levels" :value="$current" class="mb-0" />
                <x-admin.field-error :field="'levels.'.$area->value" :id="'level-'.$area->value.'-error'" />
            </div>
        @endforeach
    </div>
</fieldset>
<fieldset class="mb-3" aria-describedby="permissionsApartHint permissionsApartError">
    <legend class="form-label">Extra permissions</legend>
    <div class="form-hint mb-2" id="permissionsApartHint">No level gives these. Tick each one the role should have.</div>
    @forelse ($apart as $permission)
        <label class="form-check">
            <input class="form-check-input" type="checkbox" name="permissionsApart[]" value="{{ $permission->key }}" @checked(in_array($permission->key, $carried, true))>
            <span class="form-check-label">{{ $permission->meaning }}</span>
        </label>
    @empty
        <p class="text-secondary mb-0">There are no extra permissions.</p>
    @endforelse
    <x-admin.field-error field="permissionsApart" id="permissionsApartError" />
</fieldset>
