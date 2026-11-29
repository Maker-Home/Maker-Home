{{--
    The refusal of a form of the no-shows (Approve, Decline, End block, Excuse, Clear excuse), shown in the
    part of the page the form was sent from, in the server's words. $forms names the forms whose refusal
    is drawn here, as the start of their names (`excuseNoShow-|clearNoShowExcuse-`), every one where it is
    not given. Where $asNotice is true the refusal is the page's own, drawn as a notice (<x-refusal notice>),
    so a press that acts in place says it in the shell's place for notices (public/assets/parts.js).
--}}
@php($forms ??= 'approveBlock|declineBlock|endBlock-|excuseNoShow-|clearNoShowExcuse-')
@if ($faults->form !== null && preg_match('/^('.$forms.')/', $faults->form) === 1 && $faults->refusal !== null)
    <div class="mb-3" data-testid="noShowRefused"><x-refusal :refusal="$faults->refusal" :notice="($asNotice ?? false) === true" /></div>
@endif
