{{--
    The confirm before a record a run could not place is linked to a person by hand (MIG-3): who the person
    is, by name and by the addresses the API gives the caller, the import plugin and the record's reference,
    and what the link does. Its one form sends the link; the API then asks for a reauthentication. It is the
    last step of several, so it is a page of its own and never a modal, and its form is marked so (data-mh-page).
    The form carries $idempotencyKey, so a second press links the record once.
--}}
<x-layouts.admin title="Link a record" width="reading">
    <x-page-header :title="'Link the record to '.$person->displayName.'?'" :back="route('admin.plugins.runs.show', ['pluginId' => $run->pluginId, 'importRunId' => $run->id])" back-label="The import run" />
    <x-card title="The link" id="confirmTitle" data-testid="confirmLink">
        <dl>
            <dt>Person</dt>
            <dd data-testid="linkPerson"><x-person-link :id="$person->id" :name="$person->displayName" :photo-url="$person->photoUrl" /></dd>
            @if ($person->email !== null)
                <dt>Email address</dt>
                <dd data-testid="linkPersonEmail">{{ $person->email }}</dd>
            @endif
            @if ($person->signInAddress !== null)
                <dt>Sign-in email</dt>
                <dd data-testid="linkPersonSignIn">{{ $person->signInAddress }}</dd>
            @endif
            <dt>Imported from</dt>
            <dd>{{ $sourceName ?? 'the system you are importing from' }}</dd>
            <dt>Reference</dt>
            <dd><code>{{ $sourceReference }}</code></dd>
        </dl>
        <p>Once linked, later imports update {{ $person->displayName }}'s details from this record. You can undo a link created by mistake from the run's page.</p>
        <p class="text-secondary">You may be asked to confirm it is you.</p>
        <form method="post" action="{{ route('admin.plugins.runs.link', ['pluginId' => $run->pluginId, 'importRunId' => $run->id, 'personId' => $person->id]) }}" data-mh-page data-testid="linkRecordForm">
            @csrf
            <input type="hidden" name="pluginId" value="{{ $run->pluginId }}">
            <input type="hidden" name="sourceReference" value="{{ $sourceReference }}">
            <input type="hidden" name="{{ \App\Support\Admin\IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
            <div class="btn-list">
                <x-button :href="route('admin.plugins.runs.findPerson', ['pluginId' => $run->pluginId, 'importRunId' => $run->id, 'sourceReference' => $sourceReference])">Choose someone else</x-button>
                <x-button variant="primary">Link to {{ $person->displayName }}</x-button>
            </div>
        </form>
    </x-card>
</x-layouts.admin>
