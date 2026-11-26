{{--
    Finding the person to give a role to (App\Http\Controllers\Admin\Roles\FindPerson): each found by
    name, with the email address beside it where the API answers it, so two people of one name are told
    apart. A person found leads to their roles, where Give a role opens its form.
--}}
<x-layouts.admin title="Give a role" width="reading">
    <x-page-header title="Give a role" :back="route('admin.roles.index')" back-label="Roles">
        Find the person first.
    </x-page-header>
    <x-card title="Find the person" id="findTitle" class="mb-3">
        <form method="get" action="{{ route('admin.roles.people') }}" role="search">
            <label class="form-label" for="search">Name or email address</label>
            <div class="input-group">
                <input type="search" class="form-control" id="search" name="search" value="{{ $search ?? '' }}" minlength="2" maxlength="100" aria-describedby="searchHint">
                <button type="submit" class="btn btn-primary">Find</button>
            </div>
            <div class="form-hint" id="searchHint">At least 2 letters.</div>
        </form>
    </x-card>
    @if ($refusal !== null)
        <x-refusal :refusal="$refusal" />
    @endif
    @if ($people !== null)
        <x-card title="Found" id="foundTitle" part="foundList" testid="peopleFound" flush>
            @if ($people->items === [])
                <x-empty icon="user">No results.</x-empty>
            @else
                <div class="list-group list-group-flush">
                    @foreach ($people->items as $person)
                        <a class="list-group-item list-group-item-action" href="{{ route('admin.roles.person', ['personId' => $person->id]) }}" data-testid="personFound">
                            {{ $person->displayName }}
                            @if ($person->email !== null)
                                <span class="text-secondary d-block">{{ $person->email }}</span>
                            @endif
                        </a>
                    @endforeach
                </div>
            @endif
            <x-admin.pager target="foundList" :list="$people" :cursor="$people->nextCursor" label="Pages of the people found" :footer="true" />
        </x-card>
    @endif
</x-layouts.admin>
