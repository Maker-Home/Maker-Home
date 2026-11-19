{{--
    The roles (App\Http\Controllers\Admin\Roles\ListRoles): each with its level in every area, a page at a
    time, and how many extra permissions it has: all, for a role with the global admin permission. The table cannot stack on a phone, since each row reads across the areas, so it scrolls sideways
    in its own box with the role's name kept in view, and never pushes the page sideways. New role opens
    its form in a modal, whose save leads to the new role's page; it and Give a role are drawn disabled where the person may not change roles
    ($mayChange).
--}}
@use('App\ApiClient\Area')
@use('App\Support\Admin\Roles\RoleForm')
@php
    $headings = ['Role'];
    foreach (Area::cases() as $area) {
        $headings[] = ucfirst($area->value);
    }
    $headings[] = 'Extra permissions';
@endphp
<x-layouts.admin title="Roles">
    <x-page-header part="tabHead" title="Roles">
        <x-slot:actions>
            <x-permitted-action :when="$mayChange" label="New role" testid="newRole">
                <a class="btn btn-primary" href="{{ route('admin.roles.new') }}" data-mh-modal data-mh-page data-testid="newRole">New role</a>
            </x-permitted-action>
            <x-permitted-action :when="$mayChange" label="Give a role" testid="giveARole">
                <a class="btn btn-outline-secondary" href="{{ route('admin.roles.people') }}" data-testid="giveARole">Give a role</a>
            </x-permitted-action>
        </x-slot:actions>
    </x-page-header>
    @include('admin.roles.tabs')

    <x-tab-panel>
        <x-admin.flash />
        <x-card title="Every role" id="rolesTitle" part="rolesList" testid="roles" flush>
            @if ($roles->items === [])
                <x-empty icon="user">No roles yet.</x-empty>
            @else
                <x-table label="The roles" :headings="$headings" scroll>
                    @foreach ($roles->items as $role)
                        <tr>
                            <th scope="row"><a href="{{ route('admin.roles.show', ['roleId' => $role->id]) }}">{{ $role->name }}</a></th>
                            @foreach (Area::cases() as $area)
                                <td>{{ ucfirst(RoleForm::levelIn($role->levels, $area)) }}</td>
                            @endforeach
                            <td>{{ RoleForm::hasAllPermissions($role->permissionsApart) ? 'All' : count($role->permissionsApart) }}</td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
            <x-admin.pager target="rolesList" :cursor="$roles->nextCursor" :filters="[]" label="Pages of the roles" :footer="true" />
        </x-card>
    </x-tab-panel>
</x-layouts.admin>
