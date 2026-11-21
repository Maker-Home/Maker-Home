{{--
    The powers a role or a certification carries, as one form draws them (docs/design.md PRM-3): a level
    in each area as plain choices, and the extra permissions, given one by one, offered from the catalogue.
    A field the API refused is marked on its field, and what was typed comes back. Included by the role's
    fields (admin.roles.fields) and by the form of what a certification carries
    (admin.certifications.permissions), with $levels, the levels as stored (null for none yet); $carried,
    the extra permissions to draw ticked; $apart, the catalogue's permissions that stand apart, each
    offered; $hint, the sentence under the extra permissions; and, where the levels may not be changed,
    $levelsFixed true, which sends each level as stored, $offered, the keys of the only extra permissions
    offered, and $kept, those of the ones not offered that are sent as they stand.
--}}
@use('App\ApiClient\Area')
@use('App\ApiClient\Level')
@use('App\Support\Admin\Roles\RoleForm')
@php
    $levelsFixed = ($levelsFixed ?? false) === true;
    $offered = $offered ?? null;
    $kept = $kept ?? [];
    $choices = [];
    foreach (Level::cases() as $level) {
        $choices[$level->value] = ucfirst($level->value);
    }
@endphp
@if ($levelsFixed)
    @foreach (Area::cases() as $area)
        <input type="hidden" name="levels[{{ $area->value }}]" value="{{ RoleForm::levelIn($levels, $area) }}">
    @endforeach
@else
<fieldset class="mb-3" data-testid="roleLevels">
    <legend class="form-label">Level in each area</legend>
    <div class="row g-3">
        @foreach (Area::cases() as $area)
            @php($current = old('levels.'.$area->value, $levels === null ? 'none' : RoleForm::levelIn($levels, $area)))
            <div class="col-12 col-md-6">
                <x-choices :name="'levels['.$area->value.']'" :id="'level-'.$area->value" :label="ucfirst($area->value)" :choices="$choices" :value="$current" class="mb-0" />
                <x-admin.field-error :field="'levels.'.$area->value" :id="'level-'.$area->value.'-error'" />
            </div>
        @endforeach
    </div>
</fieldset>
@endif
<fieldset class="mb-3" aria-describedby="permissionsApartHint permissionsApartError">
    <legend class="form-label">Extra permissions</legend>
    <div class="form-hint mb-2" id="permissionsApartHint">{{ $hint }}</div>
    @forelse ($apart as $permission)
        @if ($offered !== null && ! in_array($permission->key, $offered, true))
            @if (in_array($permission->key, $kept, true))
                <input type="hidden" name="permissionsApart[]" value="{{ $permission->key }}">
            @endif
            @continue
        @endif
        <label class="form-check">
            <input class="form-check-input" type="checkbox" name="permissionsApart[]" value="{{ $permission->key }}" @checked(in_array($permission->key, $carried, true))>
            <span class="form-check-label">{{ $permission->meaning }}</span>
        </label>
    @empty
        <p class="text-secondary mb-0">There are no extra permissions.</p>
    @endforelse
    <x-admin.field-error field="permissionsApart" id="permissionsApartError" />
</fieldset>
