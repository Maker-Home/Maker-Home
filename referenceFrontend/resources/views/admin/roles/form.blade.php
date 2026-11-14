{{--
    The role form, for a new role and for changing one: its name, a level in each area, and the
    permissions that stand apart, offered from the catalogue (docs/design.md PRM-3). A field the API
    refused is marked on its field, and what was typed comes back: a sent form with no permission ticked
    comes back with none, and the role's own list is shown only on a first view. Included with $role (null for a new
    one), $apart, $action, $method and $submit, and $confirm: the id of the dialog that shows who the change
    reaches and sends the form, or null for a form sent by its own button.
--}}
@php
    $refused = session(\App\Services\Admin\AdminAnswers::REFUSAL);
    $refused = $refused instanceof \App\Support\Api\ShownRefusal ? $refused : null;
    $carried = old('name') !== null ? old('permissionsApart', []) : ($role?->permissionsApart ?? []);
    $carried = is_array($carried) ? $carried : [];
@endphp
@php($confirm ??= null)
<form method="post" action="{{ $action }}" novalidate data-testid="roleForm" id="roleForm">
    @csrf
    @if ($method !== 'POST')
        @method($method)
    @endif
    <div class="mb-3">
        <label class="form-label required" for="roleName">Name</label>
        <input type="text" @class(['form-control', 'is-invalid' => $refused?->concerns('name')]) id="roleName" name="name" value="{{ old('name', $role?->name ?? '') }}" required maxlength="100" aria-describedby="roleNameHint roleNameError">
        <div class="form-hint" id="roleNameHint">At most 100 characters.</div>
        <x-admin.field-error field="name" id="roleNameError" />
    </div>
    <fieldset class="mb-3">
        <legend class="form-label">Level in each area</legend>
        <div class="row g-2">
            @foreach (\App\ApiClient\Area::cases() as $area)
                @php($current = old('levels.'.$area->value, $role === null ? 'none' : \App\Support\Admin\Roles\RoleForm::levelIn($role->levels, $area)->value))
                <div class="col-12 col-sm-6 col-lg-3">
                    <label class="form-label" for="level-{{ $area->value }}">{{ ucfirst($area->value) }}</label>
                    <select @class(['form-select', 'is-invalid' => $refused?->concerns('levels.'.$area->value)]) id="level-{{ $area->value }}" name="levels[{{ $area->value }}]" aria-describedby="level-{{ $area->value }}-error">
                        @foreach (\App\ApiClient\Level::cases() as $level)
                            <option value="{{ $level->value }}" @selected($current === $level->value)>{{ ucfirst($level->value) }}</option>
                        @endforeach
                    </select>
                    <x-admin.field-error :field="'levels.'.$area->value" :id="'level-'.$area->value.'-error'" />
                </div>
            @endforeach
        </div>
    </fieldset>
    <fieldset class="mb-3" aria-describedby="permissionsApartError">
        <legend class="form-label">Permissions that stand apart</legend>
        @forelse ($apart as $permission)
            <label class="form-check">
                <input class="form-check-input" type="checkbox" name="permissionsApart[]" value="{{ $permission->key }}" @checked(in_array($permission->key, $carried, true))>
                <span class="form-check-label"><code>{{ $permission->key }}</code>: {{ $permission->meaning }}</span>
            </label>
        @empty
            <p class="text-secondary">The catalogue has none.</p>
        @endforelse
        <x-admin.field-error field="permissionsApart" id="permissionsApartError" />
    </fieldset>
    <p class="form-hint">Saving asks you to prove it is you again.</p>
    @if ($confirm === null)
        <button type="submit" class="btn btn-primary">{{ $submit }}</button>
    @else
        <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#{{ $confirm }}">{{ $submit }}</button>
    @endif
</form>
