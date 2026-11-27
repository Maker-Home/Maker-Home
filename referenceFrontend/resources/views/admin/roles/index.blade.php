{{--
    The roles (App\Http\Controllers\Admin\Roles\ListRoles), a page at a time: each with a count for each
    area of the permissions it holds there of those a role can be given, "65 of 71" ($grid), and the badge
    All for a role with All permissions. The table cannot stack on a phone, since each row reads across the areas, so it scrolls sideways
    in its own box with the role's name kept in view, and never pushes the page sideways. New role opens
    its form in a modal, whose save leads to the new role's page; it and Give a role are drawn disabled where the person may not change roles
    ($mayChange).
--}}
@use('App\Support\Admin\Roles\RoleForm')
@php
    $headings = ['Role'];
    foreach ($grid->cards() as $card) {
        $headings[] = $card->title;
    }
@endphp
<x-notices.from every-refusal />
<x-layouts.admin title="Roles">
    <x-slot:scripts>
        <script src="/assets/permissions.js?v={{ (int) filemtime(public_path('assets/permissions.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header part="tabHead" title="Roles">
        <x-slot:actions>
            <x-permitted-action operation="createRole" label="New role" testid="newRole">
                <a class="btn btn-primary" href="{{ route('admin.roles.new') }}" data-mh-modal data-mh-page data-testid="newRole">New role</a>
            </x-permitted-action>
            <x-permitted-action operation="giveRole" label="Give a role" testid="giveARole">
                <a class="btn btn-outline-secondary" href="{{ route('admin.roles.people') }}" data-testid="giveARole">Give a role</a>
            </x-permitted-action>
        </x-slot:actions>
    </x-page-header>
    @include('admin.roles.tabs')

    <x-tab-panel>
        <x-card title="Every role" id="rolesTitle" part="rolesList" testid="roles" flush>
            @if ($roles->items === [])
                <x-empty icon="user">No roles yet.</x-empty>
            @else
                <x-table label="The roles" :headings="$headings" scroll>
                    @foreach ($roles->items as $role)
                        <tr>
                            @php($all = RoleForm::hasAllPermissions($role->permissions))
                            <th scope="row"><a href="{{ route('admin.roles.show', ['roleId' => $role->id]) }}">{{ $role->name }}</a>@if ($all) <span class="badge bg-primary-lt" data-testid="roleAll">All</span>@endif</th>
                            @foreach ($grid->cards() as $card)
                                <td data-testid="roleCount-{{ $card->area }}">{{ $all ? 'All' : $grid->countLine($card, $role->permissions) }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </x-table>
            @endif
            <x-admin.pager target="rolesList" :list="$roles" :cursor="$roles->nextCursor" :filters="[]" label="Pages of the roles" :footer="true" />
        </x-card>
    </x-tab-panel>
</x-layouts.admin>
