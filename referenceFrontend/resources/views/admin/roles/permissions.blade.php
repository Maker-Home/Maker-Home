{{-- The catalogue of permissions (App\Http\Controllers\Admin\Roles\ListPermissions), a page at a time. --}}
<x-layouts.admin title="Permissions">
    <div class="page-header d-print-none">
        <h1 class="page-title">Permissions</h1>
        <p class="text-secondary mb-0">In each area a level gives its own permissions and those of the levels below it. Those that stand apart are given one by one. <a href="{{ route('admin.roles.ageBands') }}">The age bands</a></p>
    </div>
    <section class="card" aria-labelledby="catalogueTitle" data-testid="permissions">
        <div class="card-header"><h2 class="card-title" id="catalogueTitle">The catalogue</h2></div>
        <div class="table-responsive" tabindex="0" role="region" aria-label="The permissions, which scroll sideways on a narrow screen">
            <table class="table card-table table-vcenter">
                <thead>
                    <tr><th scope="col">Permission</th><th scope="col">Area</th><th scope="col">Level</th><th scope="col">Means</th><th scope="col">Holders</th></tr>
                </thead>
                <tbody>
                    @foreach ($permissions->items as $permission)
                        @php($level = $permission->level instanceof \BackedEnum ? $permission->level->value : $permission->level)
                        @php($area = $permission->area instanceof \BackedEnum ? $permission->area->value : $permission->area)
                        <tr>
                            <td><code>{{ $permission->key }}</code></td>
                            <td>{{ ucfirst($area) }}</td>
                            <td>
                                @if ($level === 'apart')
                                    <span class="badge bg-info-lt">Stands apart</span>
                                @else
                                    {{ ucfirst($level) }}
                                @endif
                                @if ($permission->personOnly)
                                    <span class="badge bg-secondary-lt">A person only</span>
                                @endif
                                @if ($permission->readsPersonalData)
                                    <span class="badge bg-warning-lt">Reads personal data</span>
                                @endif
                            </td>
                            <td>{{ $permission->meaning }}</td>
                            <td><a href="{{ route('admin.roles.holders', ['permissionKey' => $permission->key]) }}">Who holds it</a></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="card-footer"><x-admin.pager :cursor="$permissions->nextCursor" label="Pages of the permissions" /></div>
    </section>
</x-layouts.admin>
