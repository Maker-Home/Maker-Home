{{--
    The confirm before a record a run could not place is linked to a person by hand
    (App\Http\Controllers\Admin\Imports\ConfirmImportLink): who the person is, by name and by the
    addresses the API gives the caller, the source and the record's reference, and what the link does.
    Its one form sends the link; the API then asks for a fresh proof.
--}}
<x-layouts.admin title="Link a record">
    <div class="page-header d-print-none">
        <div class="page-pretitle"><a href="{{ route('admin.imports.show', ['importRunId' => $run->id]) }}">The import run</a></div>
        <h1 class="page-title">Link the record to {{ $person->name }}?</h1>
    </div>
    <section class="card" aria-labelledby="confirmTitle" data-testid="confirmLink">
        <div class="card-header"><h2 class="card-title" id="confirmTitle">The link</h2></div>
        <div class="card-body">
            <dl class="row">
                <dt class="col-sm-4">Person</dt>
                <dd class="col-sm-8" data-testid="linkPerson"><a href="{{ route('admin.people.show', ['personId' => $person->id]) }}">{{ $person->name }}</a></dd>
                @if ($person->email !== null)
                    <dt class="col-sm-4">Email address</dt>
                    <dd class="col-sm-8" data-testid="linkPersonEmail">{{ $person->email }}</dd>
                @endif
                @if ($person->signInAddress !== null)
                    <dt class="col-sm-4">Signs in as</dt>
                    <dd class="col-sm-8" data-testid="linkPersonSignIn">{{ $person->signInAddress }}</dd>
                @endif
                <dt class="col-sm-4">Import source</dt>
                <dd class="col-sm-8">@if ($sourceName !== null){{ $sourceName }}@else<code>{{ $run->providerId }}</code>@endif</dd>
                <dt class="col-sm-4">Source's reference</dt>
                <dd class="col-sm-8"><code>{{ $sourceReference }}</code></dd>
            </dl>
            <p>Once linked, the source is in charge of {{ $person->name }}'s details: every later run brings them up to date from this record. A link made by mistake can be undone from the run's page.</p>
            <p class="text-secondary">Linking asks you to prove it is you again.</p>
            <form method="post" action="{{ route('admin.imports.link', ['importRunId' => $run->id, 'personId' => $person->id]) }}" data-testid="linkRecordForm">
                @csrf
                <input type="hidden" name="providerId" value="{{ $run->providerId }}">
                <input type="hidden" name="sourceReference" value="{{ $sourceReference }}">
                <div class="btn-list">
                    <a class="btn btn-secondary" href="{{ route('admin.imports.findPerson', ['importRunId' => $run->id, 'sourceReference' => $sourceReference]) }}">Choose someone else</a>
                    <button type="submit" class="btn btn-primary">Link to {{ $person->name }}</button>
                </div>
            </form>
        </div>
    </section>
</x-layouts.admin>
