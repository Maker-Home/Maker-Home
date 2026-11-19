{{--
    The refusal of a form of the no-shows (Approve, Decline, End block, Excuse, Clear excuse), shown at the
    top of the page or card it was sent from, in the server's words.
--}}
@if ($faults->form !== null && preg_match('/^(approveBlock|declineBlock|endBlock-|excuseNoShow-|clearNoShowExcuse-)/', $faults->form) === 1 && $faults->refusal !== null)
    <div class="mb-3" data-testid="noShowRefused"><x-refusal :refusal="$faults->refusal" /></div>
@endif
