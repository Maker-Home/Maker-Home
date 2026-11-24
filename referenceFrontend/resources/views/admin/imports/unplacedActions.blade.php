{{--
    How one line a run could not place is settled (docs/design.md MIG-3, MIG-25), each offered where the
    API says the line takes it, and drawn disabled, with the kit's sentence, where the person may not make
    its call (unlinkImportedRecord, linkImportedRecord, settleGoneImportRecord):
    - a person's record linked by hand says so, with its person, and offers the undo of a link made by
      mistake (App\Http\Controllers\Admin\Imports\UnlinkImportedRecord) behind an "are you sure" that says
      what follows;
    - a person's record the API says can be linked ($record->linkable) leads to finding the person
      (App\Http\Controllers\Admin\Imports\FindPersonToLink), never to a typed id;
    - a record the outside system no longer gives ($record->gone) whose link ended another way, undone by
      hand or by its person leaving the household ($record->linkEnd), says how and is not offered the
      settling;
    - any other record no longer given is settled (App\Http\Controllers\Admin\Imports\SettleGoneImportRecord)
      behind an "are you sure", with a last day for a membership; after a refusal of this row
      ($refusal, given only for the row refused) the box is drawn open, and shown in the modal as it is
      drawn, with the day typed put back;
    - any other line is shown as it is.
    Each box acts in place (public/assets/parts.js), carries the page of the records it is on ($cursor)
    and redraws the records with the run's facts; its refusal is drawn under it, in the row.
--}}
@php
    use App\ApiClient\ImportLineType;
    use App\Http\Controllers\Admin\Imports\ShowImportRun;
    $endsOnField = \App\Http\Controllers\Admin\Imports\SettleGoneImportRecord::ENDS_ON_FIELD;
    $thisRow = $refusal !== null;
    $rowId = substr(hash('sha256', $record->type.' '.$record->sourceReference), 0, 16);
    $isMembership = $record->type === ImportLineType::Memberships->value;
    $endsOnAtFault = $thisRow && $refusal?->concerns($endsOnField) === true;
@endphp
@if ($record->settled)
    <span class="badge bg-success-lt" data-testid="unplacedSettled">{{ $record->gone ? 'Resolved' : 'Linked by an admin' }}</span>
    @if ($record->personId !== null)
        <a href="{{ route('admin.people.show', ['personId' => $record->personId]) }}">The person</a>
        @if (! $record->gone && $record->type === ImportLineType::People->value)
            <x-permitted-action operation="unlinkImportedRecord" label="Undo the link" testid="unlinkForm" small>
                <x-confirm-action :id="'unlink-'.$rowId" testid="unlinkForm" small label="Undo the link" :title="'Undo the link for record '.$record->sourceReference.'?'" confirm="Undo the link" :action="route('admin.plugins.runs.unlink', ['pluginId' => $run->pluginId, 'importRunId' => $run->id, 'personId' => $record->personId])" method="delete" :level="3" :target="\App\Http\Controllers\Admin\Imports\ShowImportRun::RECORDS">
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
    @endif
@elseif ($record->linkable)
    <x-permitted-action operation="linkImportedRecord" label="Find the person" testid="findPersonToLink" small>
        <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.plugins.runs.findPerson', ['pluginId' => $run->pluginId, 'importRunId' => $run->id, 'sourceReference' => $record->sourceReference]) }}" data-testid="findPersonToLink">Find the person</a>
    </x-permitted-action>
@elseif ($record->gone && $record->linkEnd === \App\ApiClient\ImportLinkEnd::Undone)
    <span class="text-secondary" data-testid="unplacedLinkEnded">Gone from the system you are importing from. An admin undid its link</span>
@elseif ($record->gone && $record->linkEnd === \App\ApiClient\ImportLinkEnd::LeftHousehold)
    <span class="text-secondary" data-testid="unplacedLinkEnded">Gone from the system you are importing from. Its link ended when the person left the household</span>
@elseif ($record->gone)
    <x-permitted-action operation="settleGoneImportRecord" label="Mark as resolved" testid="settleForm" small>
        <x-confirm-action :id="'settle-'.$rowId" testid="settleForm" tone="primary" small label="Mark as resolved" :title="'Mark record '.$record->sourceReference.' as resolved?'" confirm="Mark as resolved" :action="route('admin.plugins.runs.settle', ['pluginId' => $run->pluginId, 'importRunId' => $run->id])" :level="3" :opens="$thisRow" :target="\App\Http\Controllers\Admin\Imports\ShowImportRun::RECORDS">
            <x-slot:fields>
                <input type="hidden" name="pluginId" value="{{ $run->pluginId }}">
                <input type="hidden" name="type" value="{{ $record->type }}">
                <input type="hidden" name="{{ ShowImportRun::RECORD }}" value="{{ $record->sourceReference }}">
                @if ($cursor !== null)<input type="hidden" name="{{ ShowImportRun::CURSOR }}" value="{{ $cursor }}">@endif
            </x-slot:fields>
            <p>This record is gone from the system you are importing from. Marking it as resolved takes it off this list and out of the counts.</p>
            @if ($isMembership)
                <label class="form-label" for="endsOn-{{ $rowId }}">The membership's last day</label>
                <input type="date" @class(['form-control', 'is-invalid' => $endsOnAtFault]) id="endsOn-{{ $rowId }}" name="{{ $endsOnField }}" value="{{ $thisRow ? old($endsOnField, '') : '' }}" aria-describedby="endsOn-{{ $rowId }}Hint{{ $endsOnAtFault ? ' endsOn-'.$rowId.'Error' : '' }}" @if ($endsOnAtFault) aria-invalid="true" @endif>
                <div class="form-hint" id="endsOn-{{ $rowId }}Hint">Give a day and the membership ends on it. It then has its plan's grace period, then lapses. Leave it empty to change nothing about the membership.</div>
                @if ($endsOnAtFault)
                    <div class="invalid-feedback" id="endsOn-{{ $rowId }}Error">{{ $refusal->fields[$endsOnField] }}</div>
                @endif
            @endif
            <p class="mt-3 mb-0">You may be asked to confirm it is you.</p>
        </x-confirm-action>
    </x-permitted-action>
@else
    <span class="text-secondary">Not resolved</span>
@endif
@if ($refusal !== null)
    <div class="mt-2" data-testid="recordRefused"><x-refusal :refusal="$refusal" /></div>
@endif
