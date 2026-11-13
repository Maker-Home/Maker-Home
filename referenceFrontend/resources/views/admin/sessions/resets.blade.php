{{--
    Resetting another person's second factor (App\Http\Controllers\Admin\Sessions\FindPersonForReset):
    find the person, then reset behind a dialog that says what happens.
--}}
<x-layouts.admin title="Second factor resets">
    <div class="page-header d-print-none">
        <h1 class="page-title">Second factor resets</h1>
    </div>
    <x-admin.flash />
    <section class="card mb-3" aria-labelledby="findResetTitle">
        <div class="card-header"><h2 class="card-title" id="findResetTitle">Find the person</h2></div>
        <div class="card-body">
            <form method="get" action="{{ route('admin.sessions.resets') }}" role="search">
                <label class="form-label" for="search">Name or email address</label>
                <div class="input-group">
                    <input type="search" class="form-control" id="search" name="search" value="{{ $search ?? '' }}" maxlength="200">
                    <button type="submit" class="btn btn-primary">Find</button>
                </div>
            </form>
        </div>
    </section>
    @if ($refusal !== null)
        <x-refusal :refusal="$refusal" />
    @endif
    @if ($people !== null)
        <section class="card" aria-labelledby="foundResetTitle" data-testid="peopleFound">
            <div class="card-header"><h2 class="card-title" id="foundResetTitle">Found</h2></div>
            <div class="list-group list-group-flush">
                @forelse ($people->items as $person)
                    <div class="list-group-item">
                        <div class="row align-items-center g-2">
                            <div class="col">{{ $person->name }}</div>
                            <div class="col-auto">
                                <button type="button" class="btn btn-outline-danger btn-sm" data-bs-toggle="modal" data-bs-target="#reset-{{ $person->id }}">Reset the second factor<span class="visually-hidden"> of {{ $person->name }}</span></button>
                            </div>
                        </div>
                    </div>
                    <div class="modal modal-blur fade" id="reset-{{ $person->id }}" tabindex="-1" aria-labelledby="reset-{{ $person->id }}-title" aria-hidden="true">
                        <div class="modal-dialog modal-dialog-centered" role="document">
                            <div class="modal-content">
                                <form method="post" action="{{ route('admin.sessions.reset', ['personId' => $person->id]) }}">
                                    @csrf
                                    <div class="modal-header">
                                        <h2 class="modal-title h3" id="reset-{{ $person->id }}-title">Reset {{ $person->name }}'s second factor?</h2>
                                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                    </div>
                                    <div class="modal-body">It takes effect at once. Every other sign-in session of theirs ends, they set up a new second factor when they next sign in, and they and every system admin are told. You will be asked to prove it is you again.</div>
                                    <div class="modal-footer">
                                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Leave it</button>
                                        <button type="submit" class="btn btn-danger">Reset</button>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>
                @empty
                    <div class="list-group-item">Nobody matches.</div>
                @endforelse
            </div>
            <div class="card-footer"><x-admin.pager :cursor="$people->nextCursor" label="Pages of the people found" /></div>
        </section>
    @endif
</x-layouts.admin>
