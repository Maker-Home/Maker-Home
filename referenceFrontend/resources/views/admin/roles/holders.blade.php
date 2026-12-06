{{--
    Who has one permission, and from which roles and certifications (App\Http\Controllers\Admin\Roles\
    ListPermissionHolders, admin.roles.sources):
    the permission by its $meaning where the catalogue gives one. On a phone each person is a block.
--}}
<x-layouts.admin title="Who has this permission">
    <x-page-header title="Who has this permission" :back="route('admin.roles.permissions')" back-label="Permissions">
        {{ $meaning ?? $permissionKey }}
    </x-page-header>
    <x-card title="People with this permission" id="holdersTitle" part="holdersList" testid="permissionHolders" flush>
        @if ($holders->items === [])
            <x-empty icon="user">Nobody has this permission.</x-empty>
        @else
            <x-table label="The people" :headings="['Person', 'From']">
                @foreach ($holders->items as $holder)
                    <tr>
                        <td><x-person-link :person="$holder->person" :href="route('admin.roles.person', ['personId' => $holder->person->id])" /></td>
                        <td>@include('admin.roles.sources', ['roles' => $holder->roles, 'certifications' => $holder->certifications])</td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        <x-admin.pager target="holdersList" :list="$holders" :cursor="$holders->nextCursor" label="Pages of the people" :footer="true" />
    </x-card>
</x-layouts.admin>
