{{--
    The roles, a page at a time (PRM-3, ADM-1): each with a count for each area of the permissions it holds
    there of those a role can be given, and the badge All, its name leading to its page with the list's
    address so the page steps through the list. The table scrolls sideways in its own box, since each row
    reads across the areas and cannot stack on a phone.
--}}
@use('App\Support\Admin\Roles\RoleForm')
@php
    $headings = ['Role'];
    foreach ($grid->cards() as $card) {
        $headings[] = $card->title;
    }
@endphp
<x-layouts.admin title="Roles">
    <x-slot:scripts>
        <script src="/assets/permissions.js?v={{ (int) filemtime(public_path('assets/permissions.js')) }}" defer></script>
        <script src="/assets/pillsField.js?v={{ (int) filemtime(public_path('assets/pillsField.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header part="tabHead" title="Roles">
        <x-slot:actions>
            <x-button variant="primary" :href="route('admin.roles.new')" modal testid="newRole" data-mh-page operation="createRole">New role</x-button>
            <x-button :href="route('admin.roles.people')" testid="giveARole" operation="grantRole">Give a role</x-button>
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
                            <th scope="row"><a href="{{ route('admin.roles.show', ['roleId' => $role->id, ...$from]) }}">{{ $role->name }}</a>@if ($all) <span class="badge bg-primary-lt" data-testid="roleAll">All</span>@endif</th>
                            @foreach ($grid->cards() as $card)
                                <td data-testid="roleCount-{{ $card->area }}">{{ $all ? 'All' : $grid->countLine($card, $role->permissions) }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </x-table>
            @endif
            <x-pager target="rolesList" :list="$roles" :cursor="$roles->nextCursor" :filters="[]" label="Pages of the roles" :footer="true" />
        </x-card>
    </x-tab-panel>
</x-layouts.admin>
