{{--
    How one line a run could not place is settled (MIG-3, MIG-25), each offered where the API says the line
    takes it, and drawn disabled, with the kit's sentence, where the person may not make its call:
    - a person's record linked by hand says "Linked by an admin", with its person, and offers the undo of a
      link made by mistake behind an "are you sure" that says what follows;
    - a person's record the API says can be linked ($record->linkable) leads to finding the person, never to
      a typed id;
    - any other line is shown as it is.
    The undo acts in place, carries the page of the records it is on ($cursor) and redraws the records with
    the run's facts; its refusal ($refusal, given only for the row refused) is drawn under it, in the row.
--}}
@php
    use App\Http\Controllers\Admin\Imports\ShowImportRun;
    $rowId = substr(hash('sha256', $record->type.' '.$record->sourceReference), 0, 16);
@endphp
@if ($record->settled)
    <x-status tone="success" data-testid="unplacedSettled">Linked by an admin</x-status>
    @if ($record->person !== null)
        <a href="{{ route('admin.people.show', ['personId' => $record->person->id]) }}">The person</a>
        <x-permitted-action operation="removeImportLink" label="Undo the link" testid="unlinkForm" small>
            <x-confirm-action :id="'unlink-'.$rowId" testid="unlinkForm" small label="Undo the link" :title="'Undo the link for record '.$record->sourceReference.'?'" confirm="Undo the link" :action="route('admin.plugins.runs.unlink', ['pluginId' => $run->pluginId, 'importRunId' => $run->id, 'personId' => $record->person->id])" method="delete" :level="3" :target="\App\Http\Controllers\Admin\Imports\ShowImportRun::RECORDS">
                <x-slot:fields>
                    <input type="hidden" name="pluginId" value="{{ $run->pluginId }}">
                    <input type="hidden" name="{{ ShowImportRun::RECORD }}" value="{{ $record->sourceReference }}">
                    @if ($cursor !== null)<input type="hidden" name="{{ ShowImportRun::CURSOR }}" value="{{ $cursor }}">@endif
                </x-slot:fields>
                <p>Nothing from this import is linked to the person any more. Their details stay as they are now, and later imports no longer update them.</p>
                <p class="mb-0">The record then waits here for you to link it to the right person. You may be asked to confirm it is you.</p>
            </x-confirm-action>
        </x-permitted-action>
    @endif
@elseif ($record->linkable)
    <x-button small :href="route('admin.plugins.runs.findPerson', ['pluginId' => $run->pluginId, 'importRunId' => $run->id, 'sourceReference' => $record->sourceReference])" testid="findPersonToLink" operation="linkImportedRecord">Find the person</x-button>
@endif
@if ($refusal !== null)
    <div class="mt-2" data-testid="recordRefused"><x-refusal :refusal="$refusal" /></div>
@endif
