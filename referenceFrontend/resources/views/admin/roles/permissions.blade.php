{{--
    The catalogue of permissions (App\Http\Controllers\Admin\Roles\ListPermissions), a page at a time:
    each by what it lets a person do, with its key small under it, its area and level, and a link to who
    holds it. On a phone each permission is a block.
--}}
<x-layouts.admin title="Permissions">
    <x-page-header part="tabHead" title="Permissions">
        Each level includes the permissions of the levels below it. Extra permissions are added to a role one by one.
    </x-page-header>
    @include('admin.roles.tabs')

    <x-tab-panel>
        <x-card title="Every permission" id="catalogueTitle" part="catalogueList" testid="permissions" flush>
            @if ($permissions->items === [])
                <x-empty>There are no permissions to show.</x-empty>
            @else
                <x-table label="The permissions" :headings="['Permission', 'Area', 'Level', 'Who has it']" actions>
                    @foreach ($permissions->items as $permission)
                        @php($level = $permission->level instanceof \BackedEnum ? $permission->level->value : $permission->level)
                        @php($area = $permission->area instanceof \BackedEnum ? $permission->area->value : $permission->area)
                        <tr>
                            <td>
                                {{ $permission->meaning }}
                                <code class="d-block text-secondary small">{{ $permission->key }}</code>
                            </td>
                            <td>{{ ucfirst($area) }}</td>
                            <td>
                                @if ($level === 'apart')
                                    <span class="badge bg-info-lt">Extra</span>
                                @else
                                    {{ ucfirst($level) }}
                                @endif
                                @if ($permission->personOnly)
                                    <span class="badge bg-secondary-lt">People only</span>
                                @endif
                                @if ($permission->readsPersonalData)
                                    <span class="badge bg-warning-lt">Can see personal data</span>
                                @endif
                            </td>
                            <td><a class="btn btn-sm btn-outline-secondary" href="{{ route('admin.roles.holders', ['permissionKey' => $permission->key]) }}">Who has it</a></td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
            <x-admin.pager target="catalogueList" :cursor="$permissions->nextCursor" label="Pages of the permissions" :footer="true" />
        </x-card>
    </x-tab-panel>
</x-layouts.admin>
