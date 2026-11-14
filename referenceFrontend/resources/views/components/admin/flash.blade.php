{{--
    What the last action brought back to this page (App\Services\Admin\AdminFeedback): the sentence that
    says it was done, or the API's refusal in its own words. Each field at fault is also marked on its
    field by the form, with <x-admin.field-error>.
--}}
@php($done = app(\App\Services\Admin\AdminFeedback::class)->notice())
@php($refused = app(\App\Services\Admin\AdminFeedback::class)->refusal())
@if (is_string($done))
    <div class="alert alert-success" role="status" data-testid="done">{{ $done }}</div>
@endif
@if ($refused instanceof \App\Support\Api\ShownRefusal)
    <x-refusal :refusal="$refused" />
@endif
