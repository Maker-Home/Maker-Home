{{--
    The review a role's page's Save leads to, before anything is saved (App\Http\Controllers\Admin\Roles\ChangeRole,
    PRM-7, W-88): a step of the save drawn as a page of its own, answered at the role page's own address. $role is
    the role as it is stored. What changes, each only where it changes: its name now and after saving ($name, as
    typed); where the form drew what the role needs and it changes ($needsChanged), $needsNow and $needsAfter, the
    certifications' names now and after saving; and what is $gained and $lost, by area, row and single permission
    in the catalogue's words from $grid (admin.roles.permissionsChange). "No change." where nothing differs from
    the role as stored. Who this affects: $holders, the first page of who holds the role,
    and $stopping, the server's preview of who would stop now in words, null where nobody would. Its one form
    carries the whole of the page's form as it was typed ($typed, <x-kept-fields>), the role's version tag as the
    page read it among it, and the mark that it was reviewed, back to the page's own address ($action): Save
    sends the change and may ask the person to confirm it is them; Go back without saving draws the page again
    with what was typed, and saves nothing.
--}}
@php($nameChanged = $name !== $role->name)
<x-layouts.admin :title="'Save '.$role->name.'?'">
    <x-page-header :title="'Save '.$role->name.'?'">Nothing is saved yet. Check the change, then save.</x-page-header>
    <div class="row row-cards">
        <div class="col-12 col-lg-7">
            <section class="card" aria-labelledby="roleChangeTitle" data-testid="roleChange">
                <div class="card-header"><h2 class="card-title" id="roleChangeTitle">What changes</h2></div>
                @if ($nameChanged || $needsChanged)
                    <x-table label="The change" :headings="['What', 'Now', 'After saving']">
                        @if ($nameChanged)
                            <tr data-testid="changedName">
                                <th scope="row">Name</th>
                                <td>{{ $role->name }}</td>
                                <td>{{ $name }}</td>
                            </tr>
                        @endif
                        @if ($needsChanged)
                            <tr data-testid="changedNeeds">
                                <th scope="row">Needs</th>
                                <td>{{ $needsNow === [] ? 'Nothing' : implode(', ', $needsNow) }}</td>
                                <td>{{ $needsAfter === [] ? 'Nothing' : implode(', ', $needsAfter) }}</td>
                            </tr>
                        @endif
                    </x-table>
                @endif
                @if ($gained !== [] || $lost !== [])
                    <div class="card-body">
                        <h3 class="h4 visually-hidden">Permissions</h3>
                        @include('admin.roles.permissionsChange', ['grid' => $grid, 'gained' => $gained, 'lost' => $lost])
                    </div>
                @elseif (! $nameChanged && ! $needsChanged)
                    <div class="card-body"><p class="mb-0" data-testid="roleUnchanged">No change.</p></div>
                @endif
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
                                <li><x-person-link :person="$holding->person" /></li>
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
