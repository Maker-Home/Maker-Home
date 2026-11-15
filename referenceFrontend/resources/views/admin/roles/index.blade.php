{{-- The roles (App\Http\Controllers\Admin\Roles\ListRoles): each with its level in every area, a page at a time. --}}
<x-layouts.admin title="Roles">
    <div class="page-header d-print-none">
        <div class="row align-items-center g-2">
            <div class="col">
                <h1 class="page-title">Roles</h1>
            </div>
            <div class="col-auto">
                <div class="btn-list">
                    <a class="btn btn-primary" href="{{ route('admin.roles.new') }}">New role</a>
                    <a class="btn btn-outline-secondary" href="{{ route('admin.roles.holdings') }}">Who holds which role</a>
                    <a class="btn btn-outline-secondary" href="{{ route('admin.roles.permissions') }}">Permissions</a>
                    <a class="btn btn-outline-secondary" href="{{ route('admin.roles.ageBands') }}">Age bands</a>
                    <a class="btn btn-outline-secondary" href="{{ route('admin.roles.people') }}">Give a role</a>
                </div>
            </div>
        </div>
    </div>
    <x-admin.flash />
    <section class="card" aria-labelledby="rolesTitle" data-testid="roles">
        <div class="card-header"><h2 class="card-title" id="rolesTitle">Every role</h2></div>
        <div class="table-responsive" tabindex="0" role="region" aria-label="The roles, which scroll sideways on a narrow screen">
            <table class="table card-table table-vcenter">
                <thead>
                    <tr>
                        <th scope="col">Role</th>
                        @foreach (\App\ApiClient\Area::cases() as $area)
                            <th scope="col">{{ ucfirst($area->value) }}</th>
                        @endforeach
                        <th scope="col">Apart</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($roles->items as $role)
                        <tr>
                            <td><a href="{{ route('admin.roles.show', ['roleId' => $role->id]) }}">{{ $role->name }}</a></td>
                            @foreach (\App\ApiClient\Area::cases() as $area)
                                <td>{{ ucfirst(\App\Support\Admin\Roles\RoleForm::levelIn($role->levels, $area)) }}</td>
                            @endforeach
                            <td>{{ count($role->permissionsApart) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="10">No roles yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="card-footer"><x-admin.pager :cursor="$roles->nextCursor" :filters="[]" label="Pages of the roles" /></div>
    </section>
</x-layouts.admin>
