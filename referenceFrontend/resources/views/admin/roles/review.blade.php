{{--
    The step before a change of a role is saved (App\Http\Controllers\Admin\Roles\ReviewRoleChange): $role
    as it is stored, $name and $levels (each area's level now and after) and $apartSent as the form sent
    them, the permissions that stand apart $added and $takenAway, with their $meanings, and $holders, the
    first page of who holds the role. Its one form sends the change as typed.
--}}
<x-layouts.admin :title="'Save '.$role->name.'?'">
    <div class="page-header d-print-none">
        <h1 class="page-title">Save {{ $role->name }}?</h1>
        <p class="text-secondary mb-0">Nothing is saved yet. This is the change the form sends, beside the role as it is stored now.</p>
    </div>
    <div class="row row-cards">
        <div class="col-12 col-lg-7">
            <section class="card" aria-labelledby="roleChangeTitle" data-testid="roleChange">
                <div class="card-header"><h2 class="card-title" id="roleChangeTitle">What changes</h2></div>
                <div class="table-responsive" tabindex="0" role="region" aria-label="The change, which scrolls sideways on a narrow screen">
                    <table class="table card-table table-vcenter">
                        <thead>
                            <tr><th scope="col">What</th><th scope="col">Now</th><th scope="col">After saving</th></tr>
                        </thead>
                        <tbody>
                            <tr @if ($name !== $role->name) data-testid="changedName" @endif>
                                <th scope="row">Name</th>
                                <td>{{ $role->name }}</td>
                                <td>{{ $name }} @if ($name !== $role->name) <span class="badge bg-warning-lt">Changes</span>@endif</td>
                            </tr>
                            @foreach ($levels as $area => $level)
                                <tr @if ($level['now'] !== $level['after']) data-testid="changedLevel" @endif>
                                    <th scope="row">{{ ucfirst($area) }}</th>
                                    <td>{{ ucfirst($level['now']) }}</td>
                                    <td>{{ ucfirst($level['after']) }} @if ($level['now'] !== $level['after']) <span class="badge bg-warning-lt">Changes</span>@endif</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="card-body">
                    <h3 class="h4">Permissions that stand apart</h3>
                    @if ($added === [] && $takenAway === [])
                        <p class="mb-0" data-testid="apartUnchanged">None is added or taken away.</p>
                    @else
                        @if ($added !== [])
                            <p class="mb-1">Added:</p>
                            <ul data-testid="apartAdded">
                                @foreach ($added as $permission)
                                    <li><code>{{ $permission }}</code>{{ isset($meanings[$permission]) ? ': '.$meanings[$permission] : '' }}</li>
                                @endforeach
                            </ul>
                        @endif
                        @if ($takenAway !== [])
                            <p class="mb-1">Taken away:</p>
                            <ul class="mb-0" data-testid="apartTakenAway">
                                @foreach ($takenAway as $permission)
                                    <li><code>{{ $permission }}</code>{{ isset($meanings[$permission]) ? ': '.$meanings[$permission] : '' }}</li>
                                @endforeach
                            </ul>
                        @endif
                    @endif
                </div>
            </section>
        </div>
        <div class="col-12 col-lg-5">
            <section class="card" aria-labelledby="roleChangeReachesTitle" data-testid="roleChangeReaches">
                <div class="card-header"><h2 class="card-title" id="roleChangeReachesTitle">Who it reaches</h2></div>
                <div class="card-body">
                    @if ($holders->items === [] && $holders->nextCursor === null)
                        <p class="mb-0">Nobody holds this role, so the change reaches nobody now.</p>
                    @else
                        <p>What the change says is what each of these people may do through the role, from their next request:</p>
                        <ul>
                            @foreach ($holders->items as $holding)
                                <li>{{ $holding->person->name }}</li>
                            @endforeach
                        </ul>
                        @if ($holders->nextCursor !== null)
                            <p class="mb-0" data-testid="roleChangeReachesMore">More people hold it than are listed here, and the change reaches each of them. The role's page lists them all.</p>
                        @endif
                    @endif
                </div>
            </section>
        </div>
    </div>
    <form method="post" action="{{ route('admin.roles.change', ['roleId' => $role->id]) }}" class="mt-3" data-testid="roleChangeSend">
        @csrf
        @method('PATCH')
        <input type="hidden" name="name" value="{{ $name }}">
        @foreach ($levels as $area => $level)
            <input type="hidden" name="levels[{{ $area }}]" value="{{ $level['after'] }}">
        @endforeach
        @foreach ($apartSent as $permission)
            <input type="hidden" name="permissionsApart[]" value="{{ $permission }}">
        @endforeach
        <p class="form-hint">Saving asks you to prove it is you again.</p>
        <div class="btn-list">
            <button type="submit" class="btn btn-primary">Save the role</button>
            <a class="btn btn-secondary" href="{{ route('admin.roles.show', ['roleId' => $role->id]) }}">Go back to the role, saving nothing</a>
        </div>
    </form>
</x-layouts.admin>
