{{--
    The fields of a role, for a new role and on a role's page (PRM-3, PRM-7): its name, its permissions with
    the other roles that hold each, and Needs, the certifications it needs. Where the certifications could not
    be read, Needs is drawn closed with their refusal and sends nothing, so the role keeps what it needs; where
    $fieldsOpen is false, it is drawn with the kit's sentence.
--}}
@use('App\Support\Admin\Roles\RoleForm')
@use('App\Support\Admin\Roles\RoleNeeds')
@php
    $refused = app(\App\Services\Admin\AdminFeedback::class)->refusal();
    $given = old('name') !== null ? old(RoleForm::PERMISSIONS, []) : ($role?->permissions ?? []);
    $given = is_array($given) ? array_values(array_filter($given, is_string(...))) : [];
    $neededNamed = static fn (array $needs): array => array_map(static fn (\App\ApiClient\NeededCertification $one): array => ['id' => $one->certificationId, 'name' => $one->name], $needs);
    $neededChosen = [];
    foreach (is_array($needChoices) ? array_map(static fn (\App\ApiClient\NeededCertification $one): string => $one->certificationId, $role?->needsCertifications ?? []) : [] as $certificationId) {
        $neededChosen[] = ['id' => $certificationId, 'name' => $needChoices[$certificationId] ?? $certificationId];
    }
    $needsFault = RoleNeeds::fault($refused);
@endphp
<x-field field="name" id="roleName" label="Name" width="long" :value="old('name', $role?->name ?? '')" required maxlength="100" hint="At most 100 characters." :error="$refused?->fields['name'] ?? null" />
<x-field-error field="name" id="roleNameError" />
<div class="mb-3">
    <x-feature::permissions.permissions :grid="$grid" id="rolePermissions" :given="$given" :aside="$chips" :advanced="true" :name="RoleForm::PERMISSIONS" :level="$level ?? 3" testid="rolePermissions" />
    <x-field-error :field="RoleForm::PERMISSIONS" id="rolePermissionsError" />
</div>
@if ($needChoices instanceof \App\Support\Api\ShownRefusal)
    <x-pills-field :field="RoleNeeds::FIELD" :name="RoleNeeds::FIELD" label="Needs" :chosen="$neededNamed($role?->needsCertifications ?? [])"
                   :search="route('admin.picks.certifications')" add-label="+ Add a certification" :error="$needsFault" disabled testid="roleNeeds">
        <x-refusal :refusal="$needChoices" />
    </x-pills-field>
@else
    <input type="hidden" name="{{ RoleNeeds::DRAWN }}" value="1">
    <x-pills-field :form="$form ?? null" :field="RoleNeeds::FIELD" :name="RoleNeeds::FIELD" label="Needs" :chosen="$neededChosen"
                   :search="route('admin.picks.certifications')" add-label="+ Add a certification" :error="$needsFault"
                   hint="A holder's role works only while each certification here counts for them." :no-permission="! ($fieldsOpen ?? true)" testid="roleNeeds" />
@endif
