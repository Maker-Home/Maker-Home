{{--
    What the last form sent on a portal page left for it (App\Support\Admin\FormFaults, which
    App\Services\Admin\FormOutcome flashes): the sentence that says it was done or a refusal that named no
    form (admin.shared.done), or, for the form $form, the API's refusal in its own words. Each field at fault is also marked on its field
    (portal.shared.field).
--}}
@include('admin.shared.done')
@php($refused = $faults->refusalFor($form))
@if ($refused !== null)
    <x-refusal :refusal="$refused" />
@endif
