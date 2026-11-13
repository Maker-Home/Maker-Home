{{--
    What the last action brought back to this page (App\Services\Admin\AdminAnswers): the sentence that
    says it was done, or the API's refusal in its own words. Each field at fault is also marked on its
    field by the form, with <x-admin.field-error>.
--}}
@php($done = session(\App\Services\Admin\AdminAnswers::DONE))
@php($refused = session(\App\Services\Admin\AdminAnswers::REFUSAL))
@if (is_string($done))
    <div class="alert alert-success" role="status" data-testid="done">{{ $done }}</div>
@endif
@if ($refused instanceof \App\Support\Api\ShownRefusal)
    <x-refusal :refusal="$refused" />
@endif
