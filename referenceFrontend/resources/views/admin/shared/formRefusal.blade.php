{{-- The API's refusal of one form, shown beside it: $form names the form on its page. Where $asNotice is true the refusal is the page's own, drawn at its top as a notice (<x-refusal notice>), so a press that acts in place says it in the shell's place for notices (public/assets/parts.js). --}}
@if ($faults->refusalFor($form) !== null)
    <x-refusal :refusal="$faults->refusalFor($form)" :notice="($asNotice ?? false) === true" />
@endif
