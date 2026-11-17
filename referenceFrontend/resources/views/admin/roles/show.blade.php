{{--
    One role (App\Http\Controllers\Admin\Roles\ShowRole): who holds it, and, where $mayChange says the
    person may, the form that changes it, sent first to the step that shows the change against the role
    as stored and whose powers it reaches (ReviewRoleChange), and retiring it, which leads the page behind
    an "are you sure" box. Anyone else reads the role's levels and extra permissions, or, for a role with
    the global admin permission, that it has all permissions.
--}}
@use('App\ApiClient\Area')
@use('App\Support\Admin\Roles\RoleForm')
@inject('moments', 'App\Services\Admin\OrganizationTime')
<x-layouts.admin :title="$role->name">
    <x-page-header :title="$role->name" :back="route('admin.roles.index')" back-label="Roles">
        Created {{ $moments->show($role->createdAt) }}. Last updated {{ $moments->show($role->updatedAt) }}.
        @if ($mayChange)
            <x-slot:actions>
                <x-confirm-action id="retireRole" testid="retireRole" label="Delete the role" :title="'Delete '.$role->name.'?'" confirm="Delete" :action="route('admin.roles.retire', ['roleId' => $role->id])" method="delete">
                    <p class="mb-0">It is kept in the history and can no longer be given to anyone. A role that someone still has cannot be deleted: end it for each person first. You may be asked to confirm it is you.</p>
                </x-confirm-action>
            </x-slot:actions>
        @endif
    </x-page-header>
    <x-admin.flash />
    <div class="row row-cards">
        <div class="col-12 col-xl-7">
            <x-card title="Permissions" id="changeRoleTitle">
                @if ($mayChange)
                    @include('admin.roles.form', ['role' => $role, 'apart' => $apart])
                @elseif (RoleForm::hasAllPermissions($role->permissionsApart))
                    <p class="mb-0" data-testid="roleHasAll">This role has all permissions, including any added later, because it has the global admin permission.</p>
                @else
                    <dl class="row mb-0" data-testid="roleLevelsRead">
                        @foreach (Area::cases() as $area)
                            <dt class="col-6 col-sm-4">{{ ucfirst($area->value) }}</dt>
                            <dd class="col-6 col-sm-8">{{ ucfirst(RoleForm::levelIn($role->levels, $area)) }}</dd>
                        @endforeach
                    </dl>
                    <h3 class="h4 mt-3">Extra permissions</h3>
                    @php($given = array_values(array_filter($apart, static fn (\App\ApiClient\Permission $permission): bool => in_array($permission->key, $role->permissionsApart, true))))
                    @if ($given === [])
                        <p class="mb-0">None.</p>
                    @else
                        <ul class="mb-0">
                            @foreach ($given as $permission)
                                <li>{{ $permission->meaning }}</li>
                            @endforeach
                        </ul>
                    @endif
                @endif
            </x-card>
        </div>
        <div class="col-12 col-xl-5">
            <x-card title="Who has this role" id="holdersTitle" testid="roleHolders" flush>
                @if ($holders->items === [])
                    <x-empty icon="user">Nobody has this role.</x-empty>
                @else
                    <x-table label="Who has the role" :headings="['Person', 'Ends', 'Last used']">
                        @foreach ($holders->items as $holding)
                            <tr>
                                <td><a href="{{ route('admin.roles.person', ['personId' => $holding->person->id]) }}">{{ $holding->person->name }}</a></td>
                                <td>{{ $moments->show($holding->endsAt, 'No end date') }}</td>
                                <td>{{ $moments->show($holding->lastUsedAt, 'Not used yet') }}</td>
                            </tr>
                        @endforeach
                    </x-table>
                @endif
                <x-admin.pager :cursor="$holders->nextCursor" label="Pages of who has the role" :footer="true" />
            </x-card>
        </div>
    </div>
</x-layouts.admin>
