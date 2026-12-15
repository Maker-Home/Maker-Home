{{--
    The refusal of a row's form on a tab of the Demand page (Close, and Accept and Decline of an offer or an
    application), in the server's words, drawn at the top of the tab's list, inside the part each of those
    presses redraws (public/assets/parts.js), so it stands beside the row's buttons and stays shown when
    the row has left the list.
--}}
@if ($faults->form !== null && preg_match('/^(closeRequest|acceptOffer|declineOffer|acceptApplication|declineApplication)-/', $faults->form) === 1 && $faults->refusal !== null)
    <div class="card-body pb-0" data-testid="rowRefused"><x-refusal :refusal="$faults->refusal" /></div>
@endif
