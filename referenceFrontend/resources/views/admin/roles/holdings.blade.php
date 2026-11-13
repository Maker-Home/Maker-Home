{{--
    The report of every holding of a role (App\Http\Controllers\Admin\Roles\ListGivenRoles), with when
    each ends and was last used, so powers nobody uses can be taken back.
--}}
@inject('moments', 'App\Services\Admin\Moments')
<x-layouts.admin title="Who holds which role">
    <div class="page-header d-print-none">
        <h1 class="page-title">Who holds which role</h1>
    </div>
    <section class="card" aria-labelledby="holdingsTitle" data-testid="holdings">
        <div class="card-header"><h2 class="card-title" id="holdingsTitle">Every holding</h2></div>
        <div class="table-responsive" tabindex="0" role="region" aria-label="The holdings, which scroll sideways on a narrow screen">
            <table class="table card-table table-vcenter">
                <thead>
                    <tr><th scope="col">Person</th><th scope="col">Role</th><th scope="col">Given</th><th scope="col">Ends</th><th scope="col">Last used</th></tr>
                </thead>
                <tbody>
                    @forelse ($holdings->items as $holding)
                        <tr>
                            <td><a href="{{ route('admin.roles.person', ['personId' => $holding->person->id]) }}">{{ $holding->person->name }}</a></td>
                            <td><a href="{{ route('admin.roles.show', ['roleId' => $holding->role->id]) }}">{{ $holding->role->name }}</a></td>
                            <td>{{ $moments->show($holding->givenAt) }}</td>
                            <td>{{ $moments->show($holding->endsAt, 'When ended') }}</td>
                            <td>{{ $moments->show($holding->lastUsedAt) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5">Nobody holds a role.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="card-footer"><x-admin.pager :cursor="$holdings->nextCursor" label="Pages of the holdings" /></div>
    </section>
</x-layouts.admin>
