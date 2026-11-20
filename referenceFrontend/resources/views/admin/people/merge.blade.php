{{--
    Two records side by side before one is merged into the other (App\Http\Controllers\Admin\People\ShowMerge,
    MEM-14). $kept stays and $merged is merged into it; both histories are kept. Where either has a
    sign-in the API's answer shows, the person chooses whose is kept, and a reauthentication is asked.
    Merge is a page of its own: the merged record is gone, and its answer is the kept person's page. The
    form carries $etag, the kept record's version tag as the page read it (App\Support\Admin\RecordTags).
--}}
@php
    $withSignIn = array_values(array_filter([$kept, $merged], static fn (\App\ApiClient\Person $record): bool => $record->signInAddress !== null));
@endphp
<x-layouts.admin title="Merge two records">
    <x-page-header title="Merge two records" :back="route('admin.people.show', ['personId' => $kept->id])" :back-label="$kept->displayName" />
    @include('admin.shared.done')
    @include('admin.shared.formRefusal', ['form' => 'merge'])
    <div class="row row-cards">
        @foreach (['kept' => $kept, 'merged' => $merged] as $which => $record)
            <div class="col-12 col-md-6">
                <section class="card" aria-labelledby="{{ $which }}Title" data-testid="{{ $which }}">
                    <div class="card-header"><h2 class="card-title" id="{{ $which }}Title">{{ $which === 'kept' ? 'Stays' : 'Merged into the other' }}: {{ $record->displayName }}</h2></div>
                    <div class="card-body">
                        <dl class="row mb-0">
                            @if ($record->contactPoints !== null)
                                <dt class="col-5">Email for messages</dt><dd class="col-7">{{ $record->email ?? '—' }}</dd>
                                <dt class="col-5">Phone</dt><dd class="col-7">{{ $record->phone ?? '—' }}</dd>
                            @endif
                            @if ($record->dateOfBirth !== null)
                                <dt class="col-5">Date of birth</dt><dd class="col-7">{{ \DateTimeImmutable::createFromFormat('!Y-m-d', $record->dateOfBirth)?->format('j M Y') ?? $record->dateOfBirth }}</dd>
                            @endif
                            @if ($record->secondFactorSetUp !== null)
                                <dt class="col-5">Sign-in email</dt><dd class="col-7">{{ $record->signInAddress ?? 'None' }}</dd>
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
            <p>{{ $merged->displayName }} will be merged into {{ $kept->displayName }}. Both histories are kept. Anything {{ $kept->displayName }}'s record is missing is filled in from the other.</p>
            <form method="post" action="{{ route('admin.people.merges', ['personId' => $kept->id]) }}" data-mh-page data-testid="mergeForm">
                @csrf
                <x-record-tag :etag="$etag" />
                <input type="hidden" name="mergedPersonId" value="{{ $merged->id }}">
                @if ($withSignIn !== [])
                    <fieldset class="mb-3">
                        <legend class="form-label required">Whose sign-in is kept</legend>
                        @foreach ($withSignIn as $record)
                            <label class="form-check">
                                <input class="form-check-input" type="radio" name="keepSignInOfPersonId" value="{{ $record->id }}" required @checked(old('keepSignInOfPersonId') === $record->id)>
                                <span class="form-check-label">{{ $record->displayName }}'s, {{ $record->signInAddress }}</span>
                            </label>
                        @endforeach
                        <div class="form-hint">Only one sign-in is kept. Both email addresses get a message. You may be asked to confirm it is you.</div>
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
