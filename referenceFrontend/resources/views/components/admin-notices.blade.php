{{--
    What the page before left for this one (App\Services\Admin\SystemScreenAnswers): the sentence that says what
    was done, and the API's refusal in its own words. The sentence is marked data-mh-notice, so where a
    press redraws the page's parts in place (public/assets/parts.js) it is said in the shell's place for
    notices.
--}}
@props(['done' => null, 'refusal' => null])
@if ($done !== null)
    <div class="alert alert-success" role="status" data-mh-notice data-testid="done">{{ $done }}</div>
@endif
@if ($refusal !== null)
    <x-refusal :refusal="$refusal" />
@endif
