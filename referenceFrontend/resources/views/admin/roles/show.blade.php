{{--
    One role (App\Http\Controllers\Admin\Roles\ShowRole): the form that changes it, sent first to the step
    that shows the change against the role as stored and whose powers it reaches (ReviewRoleChange), who
    holds it, and retiring it behind a dialog that says what happens.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
<x-layouts.admin :title="$role->name">
    <div class="page-header d-print-none">
        <div class="row align-items-center g-2">
            <div class="col">
                <h1 class="page-title">{{ $role->name }}</h1>
                <p class="text-secondary mb-0">Made {{ $moments->show($role->createdAt) }}, last changed {{ $moments->show($role->updatedAt) }}</p>
            </div>
            <div class="col-auto">
                <button type="button" class="btn btn-outline-danger" data-bs-toggle="modal" data-bs-target="#retireRole">Retire the role</button>
            </div>
        </div>
    </div>
    <x-admin.flash />
    <div class="row row-cards">
        <div class="col-12 col-lg-7">
            <section class="card" aria-labelledby="changeRoleTitle">
                <div class="card-header"><h2 class="card-title" id="changeRoleTitle">What the role may do</h2></div>
                <div class="card-body">
                    @include('admin.roles.form', ['role' => $role, 'apart' => $apart, 'action' => route('admin.roles.review', ['roleId' => $role->id]), 'method' => 'POST', 'submit' => 'Review the change', 'hint' => 'The next page shows the change beside the role as it is now, and who it reaches. Nothing is saved until you save it there, which asks you to prove it is you again.'])
                </div>
            </section>
        </div>
        <div class="col-12 col-lg-5">
            <section class="card" aria-labelledby="holdersTitle" data-testid="roleHolders">
                <div class="card-header"><h2 class="card-title" id="holdersTitle">Who holds it</h2></div>
                <div class="table-responsive" tabindex="0" role="region" aria-label="Who holds the role, which scrolls sideways on a narrow screen">
                    <table class="table card-table table-vcenter">
                        <thead>
                            <tr><th scope="col">Person</th><th scope="col">Ends</th><th scope="col">Last used</th></tr>
                        </thead>
                        <tbody>
                            @forelse ($holders->items as $holding)
                                <tr>
                                    <td><a href="{{ route('admin.roles.person', ['personId' => $holding->person->id]) }}">{{ $holding->person->name }}</a></td>
                                    <td>{{ $moments->show($holding->endsAt, 'When ended') }}</td>
                                    <td>{{ $moments->show($holding->lastUsedAt) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="3">Nobody holds it.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <div class="card-footer"><x-admin.pager :cursor="$holders->nextCursor" label="Pages of who holds the role" /></div>
            </section>
        </div>
    </div>

    <div class="modal modal-blur fade" id="retireRole" tabindex="-1" aria-labelledby="retireRoleTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered" role="document">
            <div class="modal-content">
                <form method="post" action="{{ route('admin.roles.retire', ['roleId' => $role->id]) }}">
                    @csrf
                    @method('DELETE')
                    <div class="modal-header">
                        <h2 class="modal-title h3" id="retireRoleTitle">Retire {{ $role->name }}?</h2>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">The role can no longer be given. A role someone still holds is not retired: end each holding first. You will be asked to prove it is you again.</div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Keep it</button>
                        <button type="submit" class="btn btn-danger">Retire</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</x-layouts.admin>
