{{--
    How one line a run could not place is settled (docs/design.md MIG-3, MIG-25), each offered only where
    $mayLink and where the API says the line takes it:
    - a person's record linked by hand says so, with its person, and offers the undo of a link made by
      mistake (App\Http\Controllers\Admin\Imports\UnlinkImportedRecord) behind a confirm that says what follows;
    - a person's record the API says can be linked ($record->linkable) leads to finding the person
      (App\Http\Controllers\Admin\Imports\FindPersonToLink), never to a typed id;
    - a record the source no longer gives ($record->gone) whose link ended another way, undone by hand or
      by its person leaving the household ($record->linkEnd), says how and is not offered the settling;
    - any other record the source no longer gives is settled
      (App\Http\Controllers\Admin\Imports\SettleGoneImportRecord) behind a confirm, with a last day for a
      membership, put back on this row alone after a refusal ($refusal, the page's);
    - any other line is shown as it is.
--}}
@php
    use App\ApiClient\ImportLineKind;
    $endsOnField = \App\Http\Controllers\Admin\Imports\SettleGoneImportRecord::ENDS_ON_FIELD;
    $thisRow = old('sourceReference') === $record->sourceReference;
    $rowId = substr(hash('sha256', $record->kind.' '.$record->sourceReference), 0, 16);
    $isMembership = $record->kind === ImportLineKind::Memberships->value;
    $endsOnAtFault = $thisRow && $refusal?->concerns($endsOnField) === true;
@endphp
@if ($record->settled)
    <span class="badge bg-success-lt" data-testid="unplacedSettled">{{ $record->gone ? 'Settled' : 'Linked by hand' }}</span>
    @if ($record->personId !== null)
        <a href="{{ route('admin.people.show', ['personId' => $record->personId]) }}">The person</a>
        @if ($mayLink && ! $record->gone && $record->kind === ImportLineKind::People->value)
            <button type="button" class="btn btn-sm btn-outline-danger ms-2" data-bs-toggle="modal" data-bs-target="#unlink-{{ $rowId }}">Undo the link</button>
            <div class="modal modal-blur fade" id="unlink-{{ $rowId }}" tabindex="-1" aria-labelledby="unlink-{{ $rowId }}Title" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered" role="document">
                    <form class="modal-content" method="post" action="{{ route('admin.imports.unlink', ['importRunId' => $run->id, 'personId' => $record->personId]) }}" data-testid="unlinkForm">
                        @csrf
                        @method('DELETE')
                        <input type="hidden" name="providerId" value="{{ $run->providerId }}">
                        <div class="modal-header">
                            <h2 class="modal-title h3" id="unlink-{{ $rowId }}Title">Undo the link of {{ $record->sourceReference }}?</h2>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <p>Every record of this source that leads to the person stops leading there. The person's details stay as they are now, and the source is no longer in charge of them.</p>
                            <p class="mb-0">The record waits to be linked again by hand, to the right person. Undoing it asks you to prove it is you again.</p>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Keep the link</button>
                            <button type="submit" class="btn btn-danger">Undo the link</button>
                        </div>
                    </form>
                </div>
            </div>
        @endif
    @endif
@elseif ($mayLink && $record->linkable)
    <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.imports.findPerson', ['importRunId' => $run->id, 'sourceReference' => $record->sourceReference]) }}" data-testid="findPersonToLink">Find the person</a>
@elseif ($record->gone && $record->linkEnd === \App\ApiClient\ImportLinkEnd::Undone)
    <span class="text-secondary" data-testid="unplacedLinkEnded">No longer given, and its link was undone by hand</span>
@elseif ($record->gone && $record->linkEnd === \App\ApiClient\ImportLinkEnd::LeftHousehold)
    <span class="text-secondary" data-testid="unplacedLinkEnded">No longer given, and its link ended when its person left the household</span>
@elseif ($mayLink && $record->gone)
    <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#settle-{{ $rowId }}">Settle it</button>
    <div class="modal modal-blur fade" id="settle-{{ $rowId }}" tabindex="-1" aria-labelledby="settle-{{ $rowId }}Title" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered" role="document">
            <form class="modal-content" method="post" action="{{ route('admin.imports.settle', ['importRunId' => $run->id]) }}" data-testid="settleForm" novalidate>
                @csrf
                <input type="hidden" name="providerId" value="{{ $run->providerId }}">
                <input type="hidden" name="kind" value="{{ $record->kind }}">
                <input type="hidden" name="sourceReference" value="{{ $record->sourceReference }}">
                <div class="modal-header">
                    <h2 class="modal-title h3" id="settle-{{ $rowId }}Title">Settle {{ $record->sourceReference }}?</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p>The source no longer gives this record. Settling it says it is dealt with: it is listed and counted no more.</p>
                    @if ($isMembership)
                        <label class="form-label" for="endsOn-{{ $rowId }}">Its last day</label>
                        <input type="date" @class(['form-control', 'is-invalid' => $endsOnAtFault]) id="endsOn-{{ $rowId }}" name="{{ $endsOnField }}" value="{{ $thisRow ? old($endsOnField, '') : '' }}" aria-describedby="endsOn-{{ $rowId }}Hint{{ $endsOnAtFault ? ' endsOn-'.$rowId.'Error' : '' }}" @if ($endsOnAtFault) aria-invalid="true" @endif>
                        <div class="form-hint" id="endsOn-{{ $rowId }}Hint">Given, every span of the membership that reads later is ended on it, and it is in grace for its plan's grace days, then lapsed. Left empty, nothing of the membership changes.</div>
                        @if ($endsOnAtFault)
                            <div class="invalid-feedback" id="endsOn-{{ $rowId }}Error">{{ $refusal->fields[$endsOnField] }}</div>
                        @endif
                    @endif
                    <p class="mt-3 mb-0">Settling it asks you to prove it is you again.</p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Leave it</button>
                    <button type="submit" class="btn btn-primary">Settle it</button>
                </div>
            </form>
        </div>
    </div>
@else
    <span class="text-secondary">Not settled</span>
@endif
