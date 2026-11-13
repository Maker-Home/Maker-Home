{{-- The API's refusal of one form, shown beside it: $form names the form on its page. --}}
@if ($faults->refusalFor($form) !== null)
    <x-refusal :refusal="$faults->refusalFor($form)" />
@endif
