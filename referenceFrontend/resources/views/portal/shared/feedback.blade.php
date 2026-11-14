{{--
    What the last form sent on a portal page left for it (App\Support\Admin\FormFaults, which
    App\Services\Admin\FormOutcome flashes): the sentence that says it was done, or, for the form $form,
    the API's refusal in its own words. Each field at fault is also marked on its field
    (portal.shared.field).
--}}
@if ($faults->done !== null)
    <div class="alert alert-success" role="status" data-testid="done">{{ $faults->done }}</div>
@endif
@php($refused = $faults->refusalFor($form))
@if ($refused !== null)
    <x-refusal :refusal="$refused" />
@endif
