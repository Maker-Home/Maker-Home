{{--
    The step before a change of a role is saved (App\Http\Controllers\Admin\Roles\ReviewRoleChange): $role
    as it is stored, $name and $levels (each area's level now and after) and $apartSent as the form sent
    them, the extra permissions $added and $takenAway, with their $meanings, and $holders, the
    first page of who holds the role. Where the form drew what the role needs, $needsSent, the ids it sent,
    with $needsNow and $needsAfter, the certifications' names now and after saving, and $stopping, the
    server's preview of who would stop now in words, null where nobody would; otherwise all three null. Its one form sends the change as typed, and is a page of its own: the
    last step of the change, whose answer is the role's page. It carries the version tag of the role as this
    step read it, the role the person checks the change against (App\Support\Admin\RecordTags).
--}}
<x-layouts.admin :title="'Save '.$role->name.'?'">
    <x-page-header :title="'Save '.$role->name.'?'">Nothing is saved yet. Check the change, then save.</x-page-header>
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
                                <td>{{ $name }} @if ($name !== $role->name) <span class="badge bg-warning-lt">Changed</span>@endif</td>
                            </tr>
                            @foreach ($levels as $area => $level)
                                <tr @if ($level['now'] !== $level['after']) data-testid="changedLevel" @endif>
                                    <th scope="row">{{ ucfirst($area) }}</th>
                                    <td>{{ ucfirst($level['now']) }}</td>
                                    <td>{{ ucfirst($level['after']) }} @if ($level['now'] !== $level['after']) <span class="badge bg-warning-lt">Changed</span>@endif</td>
                                </tr>
                            @endforeach
                            @if ($needsAfter !== null)
                                @php($needsChanged = array_diff($needsNow, $needsAfter) !== [] || array_diff($needsAfter, $needsNow) !== [])
                                <tr @if ($needsChanged) data-testid="changedNeeds" @endif>
                                    <th scope="row">Needs</th>
                                    <td>{{ $needsNow === [] ? 'Nothing' : implode(', ', $needsNow) }}</td>
                                    <td>{{ $needsAfter === [] ? 'Nothing' : implode(', ', $needsAfter) }} @if ($needsChanged) <span class="badge bg-warning-lt">Changed</span>@endif</td>
                                </tr>
                            @endif
                        </tbody>
                    </table>
                </div>
                <div class="card-body">
                    <h3 class="h4">Extra permissions</h3>
                    @if ($added === [] && $takenAway === [])
                        <p class="mb-0" data-testid="apartUnchanged">No change.</p>
                    @else
                        @if ($added !== [])
                            <p class="mb-1">Added:</p>
                            <ul data-testid="apartAdded">
                                @foreach ($added as $permission)
                                    <li>{{ $meanings[$permission] ?? $permission }}</li>
                                @endforeach
                            </ul>
                        @endif
                        @if ($takenAway !== [])
                            <p class="mb-1">Taken away:</p>
                            <ul class="mb-0" data-testid="apartTakenAway">
                                @foreach ($takenAway as $permission)
                                    <li>{{ $meanings[$permission] ?? $permission }}</li>
                                @endforeach
                            </ul>
                        @endif
                    @endif
                </div>
            </section>
        </div>
        <div class="col-12 col-lg-5">
            <section class="card" aria-labelledby="roleChangeReachesTitle" data-testid="roleChangeReaches">
                <div class="card-header"><h2 class="card-title" id="roleChangeReachesTitle">Who this affects</h2></div>
                <div class="card-body">
                    @if ($stopping !== null)
                        <p class="text-danger" data-testid="roleNeedsStopping">{{ $stopping }}</p>
                    @endif
                    @if ($holders->items === [] && $holders->nextCursor === null)
                        <p class="mb-0">Nobody has this role, so the change affects nobody now.</p>
                    @else
                        <p>These people have the role. The change applies to them right away:</p>
                        <ul>
                            @foreach ($holders->items as $holding)
                                <li>{{ $holding->person->name }}</li>
                            @endforeach
                        </ul>
                        @if ($holders->nextCursor !== null)
                            <p class="mb-0" data-testid="roleChangeReachesMore">More people have this role than are listed here, and the change affects them all. The role's page lists everyone.</p>
                        @endif
                    @endif
                </div>
            </section>
        </div>
    </div>
    <form method="post" action="{{ route('admin.roles.change', ['roleId' => $role->id]) }}" class="mt-3" data-mh-page data-testid="roleChangeSend">
        @csrf
        @method('PATCH')
        <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), null, $role->etag)" />
        <input type="hidden" name="name" value="{{ $name }}">
        @foreach ($levels as $area => $level)
            <input type="hidden" name="levels[{{ $area }}]" value="{{ $level['after'] }}">
        @endforeach
        @foreach ($apartSent as $permission)
            <input type="hidden" name="permissionsApart[]" value="{{ $permission }}">
        @endforeach
        @if ($needsSent !== null)
            <input type="hidden" name="{{ \App\Support\Admin\Roles\RoleNeeds::DRAWN }}" value="1">
            @foreach ($needsSent as $certificationId)
                <input type="hidden" name="{{ \App\Support\Admin\Roles\RoleNeeds::FIELD }}[]" value="{{ $certificationId }}">
            @endforeach
        @endif
        <p class="form-hint">You may be asked to confirm it is you.</p>
        <div class="btn-list">
            <button type="submit" class="btn btn-primary">Save the role</button>
            <a class="btn btn-secondary" href="{{ route('admin.roles.show', ['roleId' => $role->id]) }}">Go back without saving</a>
        </div>
    </form>
</x-layouts.admin>
