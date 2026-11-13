{{--
    What the page before left for this one (App\Services\Admin\SystemScreenAnswers): the sentence that says what
    was done, and the API's refusal in its own words.
--}}
@props(['done' => null, 'refusal' => null])
@if ($done !== null)
    <div class="alert alert-success" role="status" data-testid="done">{{ $done }}</div>
@endif
@if ($refusal !== null)
    <x-refusal :refusal="$refusal" />
@endif
