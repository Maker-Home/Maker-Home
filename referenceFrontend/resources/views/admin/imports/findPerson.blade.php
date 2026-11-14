{{--
    Finding the person here a record a run could not place is (App\Http\Controllers\Admin\Imports\FindPersonToLink):
    the record and its source named above the search, and each person found by name, with the email
    address beside it where the API answers it, so two people of one name are told apart. Each leads to
    the confirm that names them; nothing is sent from this page.
--}}
<x-layouts.admin title="Link a record">
    <div class="page-header d-print-none">
        <div class="page-pretitle"><a href="{{ route('admin.imports.show', ['importRunId' => $run->id]) }}">The import run</a></div>
        <h1 class="page-title">Link a record to a person</h1>
        <p class="mb-0" data-testid="linkRecord">The record <code>{{ $sourceReference }}</code> from @if ($sourceName !== null){{ $sourceName }}@else<code>{{ $run->providerId }}</code>@endif</p>
    </div>
    <section class="card mb-3" aria-labelledby="findTitle">
        <div class="card-header"><h2 class="card-title" id="findTitle">Find the person</h2></div>
        <div class="card-body">
            <form method="get" action="{{ route('admin.imports.findPerson', ['importRunId' => $run->id]) }}" role="search" data-testid="findPersonForm">
                <input type="hidden" name="sourceReference" value="{{ $sourceReference }}">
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
                    <a class="list-group-item list-group-item-action" href="{{ route('admin.imports.confirmLink', ['importRunId' => $run->id, 'personId' => $person->id, 'sourceReference' => $sourceReference]) }}" data-testid="personFound">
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
