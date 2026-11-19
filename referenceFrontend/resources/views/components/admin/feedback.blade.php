{{--
    What an admin form's last call said, on the page it came back to (App\Services\Admin\AdminFeedback):
    the API's refusal in its own words, or a sentence that the change was made. Both are the page's own,
    drawn at its top, and marked data-mh-notice, so where a press redraws the page's parts in place
    (public/assets/parts.js) the sentence is said in the shell's place for notices. A refusal of one form
    is drawn beside that form, in its part, and not here.
--}}
@props(['refusal' => null, 'notice' => null])
@if ($refusal !== null)
    <x-refusal :refusal="$refusal" notice />
@endif
@if ($notice !== null)
    <div class="alert alert-success" role="status" data-mh-notice data-testid="notice">{{ $notice }}</div>
@endif
