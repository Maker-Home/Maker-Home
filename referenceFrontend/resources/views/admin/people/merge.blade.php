{{--
    Two records side by side before one is merged into the other (App\Http\Controllers\Admin\People\ShowMerge,
    MEM-14). $kept stays and $merged is merged into it; both histories are kept. Where either has a
    sign-in the API's answer shows, the person chooses whose is kept, and a fresh proof is asked.
--}}
@php
    $withSignIn = array_values(array_filter([$kept, $merged], static fn (\App\ApiClient\Person $record): bool => $record->signInAddress !== null));
@endphp
<x-layouts.admin title="Merge two records">
    <div class="page-header d-print-none">
        <div class="page-pretitle"><a href="{{ route('admin.people.show', ['personId' => $kept->id]) }}">{{ $kept->name }}</a></div>
        <h1 class="page-title">Merge two records</h1>
    </div>
    @include('admin.shared.done')
    @include('admin.shared.formRefusal', ['form' => 'merge'])
    <div class="row row-cards">
        @foreach (['kept' => $kept, 'merged' => $merged] as $which => $record)
            <div class="col-12 col-md-6">
                <section class="card" aria-labelledby="{{ $which }}Title" data-testid="{{ $which }}">
                    <div class="card-header"><h2 class="card-title" id="{{ $which }}Title">{{ $which === 'kept' ? 'Kept' : 'Merged into it' }}: {{ $record->name }}</h2></div>
                    <div class="card-body">
                        <dl class="row mb-0">
                            @if ($record->contactPoints !== null)
                                <dt class="col-5">Email for messages</dt><dd class="col-7">{{ $record->email ?? '—' }}</dd>
                                <dt class="col-5">Phone</dt><dd class="col-7">{{ $record->phone ?? '—' }}</dd>
                            @endif
                            @if ($record->dateOfBirth !== null)
                                <dt class="col-5">Date of birth</dt><dd class="col-7">{{ $record->dateOfBirth }}</dd>
                            @endif
                            @if ($record->secondFactorSetUp !== null)
                                <dt class="col-5">Signs in with</dt><dd class="col-7">{{ $record->signInAddress ?? 'No sign-in' }}</dd>
                            @endif
                        </dl>
                    </div>
                </section>
            </div>
        @endforeach
    </div>
    <section class="card mt-3" aria-labelledby="mergeTitle">
        <div class="card-header"><h2 class="card-title" id="mergeTitle">The merge</h2></div>
        <div class="card-body">
            <p>{{ $merged->name }} is merged into {{ $kept->name }}. Both histories are kept, and the record kept takes from the other what it lacks.</p>
            <form method="post" action="{{ route('admin.people.merges', ['personId' => $kept->id]) }}" data-testid="mergeForm">
                @csrf
                <input type="hidden" name="mergedPersonId" value="{{ $merged->id }}">
                @if ($withSignIn !== [])
                    <fieldset class="mb-3">
                        <legend class="form-label required">Whose sign-in is kept</legend>
                        @foreach ($withSignIn as $record)
                            <label class="form-check">
                                <input class="form-check-input" type="radio" name="keepSignInOfPersonId" value="{{ $record->id }}" required @checked(old('keepSignInOfPersonId') === $record->id)>
                                <span class="form-check-label">{{ $record->name }}'s, {{ $record->signInAddress }}</span>
                            </label>
                        @endforeach
                        <div class="form-hint">Exactly one sign-in is kept, and both addresses are told. You will be asked to prove it is you.</div>
                    </fieldset>
                @endif
                <div class="btn-list">
                    <button type="submit" class="btn btn-danger">Merge</button>
                    <a class="btn btn-secondary" href="{{ route('admin.people.merge', ['personId' => $merged->id, 'mergedPersonId' => $kept->id]) }}">Keep the other record instead</a>
                </div>
            </form>
        </div>
    </section>
</x-layouts.admin>
