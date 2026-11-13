{{-- Who holds one permission, and through which roles (App\Http\Controllers\Admin\Roles\ListPermissionHolders). --}}
<x-layouts.admin :title="'Who holds '.$permissionKey">
    <div class="page-header d-print-none">
        <h1 class="page-title">Who holds <code>{{ $permissionKey }}</code></h1>
    </div>
    <section class="card" aria-labelledby="holdersTitle" data-testid="permissionHolders">
        <div class="card-header"><h2 class="card-title" id="holdersTitle">Holders</h2></div>
        <div class="table-responsive" tabindex="0" role="region" aria-label="The holders, which scroll sideways on a narrow screen">
            <table class="table card-table table-vcenter">
                <thead>
                    <tr><th scope="col">Person</th><th scope="col">Through</th></tr>
                </thead>
                <tbody>
                    @forelse ($holders->items as $holder)
                        <tr>
                            <td><a href="{{ route('admin.roles.person', ['personId' => $holder->person->id]) }}">{{ $holder->person->name }}</a></td>
                            <td>
                                @foreach ($holder->roles as $role)
                                    <a href="{{ route('admin.roles.show', ['roleId' => $role->id]) }}">{{ $role->name }}</a>@if (! $loop->last), @endif
                                @endforeach
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="2">Nobody holds it.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="card-footer"><x-admin.pager :cursor="$holders->nextCursor" label="Pages of the holders" /></div>
    </section>
</x-layouts.admin>
