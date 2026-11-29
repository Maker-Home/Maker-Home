{{--
    The review a role's page's Save leads to, before anything is saved (App\Http\Controllers\Admin\Roles\ChangeRole,
    PRM-7, W-88): a step of the save drawn as a page of its own, answered at the role page's own address. $role is
    the role as it is stored. What changes: its name now and after saving ($name, as typed); where the form drew
    what the role needs, $needsNow and $needsAfter, the certifications' names now and after saving, otherwise
    $needsAfter null; and what is $gained and $lost, by area, row and single permission in the catalogue's words
    from $grid (admin.roles.permissionsChange). Who this affects: $holders, the first page of who holds the role,
    and $stopping, the server's preview of who would stop now in words, null where nobody would. Its one form
    carries the whole of the page's form as it was typed ($typed, <x-kept-fields>), the role's version tag as the
    page read it among it, and the mark that it was reviewed, back to the page's own address ($action): Save
    sends the change and may ask the person to confirm it is them; Go back without saving draws the page again
    with what was typed, and saves nothing.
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
                                <td>{{ $name }} @if ($name !== $role->name) <x-status tone="warning">Changed</x-status>@endif</td>
                            </tr>
                            @if ($needsAfter !== null)
                                @php($needsChanged = array_diff($needsNow, $needsAfter) !== [] || array_diff($needsAfter, $needsNow) !== [])
                                <tr @if ($needsChanged) data-testid="changedNeeds" @endif>
                                    <th scope="row">Needs</th>
                                    <td>{{ $needsNow === [] ? 'Nothing' : implode(', ', $needsNow) }}</td>
                                    <td>{{ $needsAfter === [] ? 'Nothing' : implode(', ', $needsAfter) }} @if ($needsChanged) <x-status tone="warning">Changed</x-status>@endif</td>
                                </tr>
                            @endif
                        </tbody>
                    </table>
                </div>
                <div class="card-body">
                    <h3 class="h4 visually-hidden">Permissions</h3>
                    @include('admin.roles.permissionsChange', ['grid' => $grid, 'gained' => $gained, 'lost' => $lost])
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
    <form method="post" action="{{ $action }}" class="mt-3" data-mh-page data-testid="roleChangeSend">
        @csrf
        @method('PATCH')
        <x-kept-fields :values="$typed" />
        <input type="hidden" name="{{ \App\Http\Controllers\Admin\Roles\ChangeRole::REVIEWED }}" value="1">
        <p class="form-hint">You may be asked to confirm it is you.</p>
        <div class="btn-list">
            <x-button variant="primary" testid="reviewSave">Save</x-button>
            <x-button :name="\App\Http\Controllers\Admin\Roles\ChangeRole::BACK" value="1" testid="reviewBack">Go back without saving</x-button>
        </div>
    </form>
</x-layouts.admin>
