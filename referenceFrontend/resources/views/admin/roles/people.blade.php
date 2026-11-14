{{--
    Finding the person to give a role to (App\Http\Controllers\Admin\Roles\FindPerson): each found by
    name, with the email address beside it where the API answers it, so two people of one name are told apart.
--}}
<x-layouts.admin title="Give a role">
    <div class="page-header d-print-none">
        <h1 class="page-title">Give a role</h1>
    </div>
    <section class="card mb-3" aria-labelledby="findTitle">
        <div class="card-header"><h2 class="card-title" id="findTitle">Find the person</h2></div>
        <div class="card-body">
            <form method="get" action="{{ route('admin.roles.people') }}" role="search">
                <label class="form-label" for="search">Name or email address</label>
                <div class="input-group">
                    <input type="search" class="form-control" id="search" name="search" value="{{ $search ?? '' }}" minlength="2" maxlength="100" aria-describedby="searchHint">
                    <button type="submit" class="btn btn-primary">Find</button>
                </div>
                <div class="form-hint" id="searchHint">At least 2 letters, at most 100.</div>
            </form>
        </div>
    </section>
    @if ($refusal !== null)
        <x-refusal :refusal="$refusal" />
    @endif
    @if ($people !== null)
        <section class="card" aria-labelledby="foundTitle" data-testid="peopleFound">
            <div class="card-header"><h2 class="card-title" id="foundTitle">Found</h2></div>
            <div class="list-group list-group-flush">
                @forelse ($people->items as $person)
                    <a class="list-group-item list-group-item-action" href="{{ route('admin.roles.person', ['personId' => $person->id]) }}" data-testid="personFound">
                        {{ $person->name }}
                        @if ($person->email !== null)
                            <span class="text-secondary d-block">{{ $person->email }}</span>
                        @endif
                    </a>
                @empty
                    <div class="list-group-item">Nobody matches.</div>
                @endforelse
            </div>
            <div class="card-footer"><x-admin.pager :cursor="$people->nextCursor" label="Pages of the people found" /></div>
        </section>
    @endif
</x-layouts.admin>
