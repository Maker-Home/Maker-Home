{{--
    What the last form sent on a portal page left for the form $form (App\Support\Admin\FormFaults, which
    App\Services\Admin\FormOutcome flashes): the API's refusal in its own words. Each field at fault is
    also marked on its field (portal.shared.field). The sentence that says it was done, and a refusal that
    named no form, are the page's notice (<x-notices>).
--}}
@php($refused = $faults->refusalFor($form))
@if ($refused !== null)
    <x-refusal :refusal="$refused" />
@endif
