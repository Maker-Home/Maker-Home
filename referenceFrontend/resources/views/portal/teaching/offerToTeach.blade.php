{{--
    Offer to teach (App\Http\Controllers\Portal\Teaching\ShowOfferToTeach, EVT-18, POR-12), a page of its
    own made for a phone (<x-modal-page>), the course's name or the class's title ($line) under its title.
    For a course ($courseId), Dates you can teach: the dates typed, or one empty date, the first required, with
    Remove on each and "+ Add date" under them (<x-repeater>, portal.teaching.offerDate); for a class
    ($eventId), none. Note, and Submit. A refusal is drawn at the top in the server's words and
    at each field it names, what was typed kept. $idempotencyKey is the key the form sends, so a second
    press offers once. For a course it is a full-width form, the dates beside the note on a desktop.
--}}
@use('App\Support\Admin\IdempotencyKeys')
<x-layouts.portal :title="$title" :width="$courseId !== null ? 'full' : 'reading'">
    <x-modal-page :title="$title" id="offerToTeach" testid="offerToTeachForm" save="Submit" :width="$courseId !== null ? 'full' : 'reading'"
                  :back="$back" :action="$action" :refusal="$faults->refusalFor($form)">
        <x-slot:line>{{ $line }}</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @if ($courseId !== null)
            <input type="hidden" name="courseId" value="{{ $courseId }}">
            <fieldset class="mb-3" data-testid="offerDates">
                <legend class="form-label">Dates you can teach</legend>
                @php
                    $dates = [];
                    foreach ($faults->form === $form && is_array(old('starts')) ? array_keys(old('starts')) : [] as $at) {
                        $dates[(int) $at] = [];
                    }
                @endphp
                <x-repeater name="starts" thing="date" :rows="$dates" :blank="[]" row="portal.teaching.offerDate" :with="['form' => $form, 'faults' => $faults, 'first' => array_key_first($dates) ?? 0]" />
            </fieldset>
        @else
            <input type="hidden" name="eventId" value="{{ $eventId }}">
        @endif
        @include('admin.shared.field', ['form' => $form, 'field' => 'note', 'name' => 'note', 'label' => 'Note', 'type' => 'textarea'])
    </x-modal-page>
</x-layouts.portal>
