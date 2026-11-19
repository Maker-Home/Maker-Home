{{--
    Offer to teach (App\Http\Controllers\Portal\Teaching\ShowOfferToTeach, EVT-18, POR-12), a page of its
    own made for a phone (<x-modal-page>), the course's name or the class's title ($line) under its title.
    For a course ($courseId), Dates you can teach: $dates fields of a date and a time, the first required;
    for a class ($eventId), none. Note, and Submit. A refusal is drawn at the top in the server's words and
    at each field it names, what was typed kept. $idempotencyKey is the key the form sends, so a second
    press offers once.
--}}
@use('App\Support\Admin\IdempotencyKeys')
<x-layouts.portal :title="$title" width="reading">
    <x-modal-page :title="$title" id="offerToTeach" testid="offerToTeachForm" save="Submit"
                  :back="$back" :action="$action" :refusal="$faults->refusalFor($form)">
        <x-slot:line>{{ $line }}</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @if ($courseId !== null)
            <input type="hidden" name="courseId" value="{{ $courseId }}">
            <fieldset class="mb-3" data-testid="offerDates">
                <legend class="form-label">Dates you can teach</legend>
                @for ($at = 0; $at < $dates; $at++)
                    @include('admin.shared.field', ['form' => $form, 'field' => 'starts.'.$at, 'name' => 'starts['.$at.']', 'label' => 'Date '.($at + 1), 'type' => 'datetime-local', 'required' => $at === 0])
                @endfor
            </fieldset>
        @else
            <input type="hidden" name="eventId" value="{{ $eventId }}">
        @endif
        @include('admin.shared.field', ['form' => $form, 'field' => 'note', 'name' => 'note', 'label' => 'Note', 'type' => 'textarea'])
    </x-modal-page>
</x-layouts.portal>
