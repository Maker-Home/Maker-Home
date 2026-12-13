{{--
    The fields of a role, for a new role and on a role's page, which is its form (docs/design.md PRM-3): its name, then its
    permissions in the permissions component (<x-feature::permissions.permissions>), a tick box form whose every input is a
    single permission, sent under `permissions[]`, with Advanced, and at the right of each opened
    permission a chip for each other role that holds it ($chips). All permissions sits above the cards; a
    role with it reads All on every card. A field the API refused is marked on its field, and what was
    ticked comes back: a sent form with nothing ticked comes back with nothing, and the role's own list is
    shown only on a first view. Under them, Needs: a line of pills (<x-pills-field>) of the certifications the
    role needs, named from $needChoices (each name by its id), each added through a search by name
    (admin.picks.certifications), with a mark that the line was drawn (App\Support\Admin\Roles\RoleNeeds);
    where the certifications could not be read, the line is drawn closed with their refusal, sends nothing,
    and the role keeps what it needs; where $fieldsOpen is false, it is drawn with the kit's sentence.
    Included with $form, the form's name, $role (null for a new one), $grid, $chips and $needChoices, and
    $level, the heading level of the cards' titles: 3 under the role's section, 2 straight under a new
    role's title.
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
