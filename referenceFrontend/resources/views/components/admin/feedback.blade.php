{{--
    What an admin form's last call said, on the page it came back to (App\Services\Admin\AdminFeedback):
    the API's refusal in its own words, or a sentence that the change was made.
--}}
@props(['refusal' => null, 'notice' => null])
@if ($refusal !== null)
    <x-refusal :refusal="$refusal" />
@endif
@if ($notice !== null)
    <div class="alert alert-success" role="status" data-testid="notice">{{ $notice }}</div>
@endif
