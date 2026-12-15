{{--
    Mark completed for a class whose program grants more than one certification
    (App\Services\Sessions\RosterCompletion, EVT-10, CERT-3), in the layout of the roster it was opened from
    ($layout). It is a form's own page (<x-modal-page>): the roster opens it in a modal, and it is a page
    of its own with script off. The person's name ($name) under the title, a box for each certification
    the class grants ($certifications), ticked as $ticked says, or as they were sent where the form was
    refused ($refusal), and Mark completed, which sends the ones ticked to $action as a PUT, with the
    version tag of the person's row of the roster ($etag). The form always
    sends the field ($field) once empty, so that no box ticked still says none was earned. Where the
    roster could not be read ($readRefused) the server's words stand in the form's place.
--}}
<x-dynamic-component :component="$layout" :title="$title" width="reading">
    @if ($readRefused !== null)
        <x-page-header :title="$title" :back="$back" back-label="Roster" />
        <div data-testid="completionRefused"><x-refusal :refusal="$readRefused" /></div>
    @else
        @php
            $shown = $refusal !== null ? array_values(array_filter((array) old($field, []), 'is_string')) : $ticked;
        @endphp
        <x-modal-page :title="$title" id="completion" testid="completionForm" :save="$title" method="put"
                      :back="$back" :action="$action" :refusal="$refusal" :etag="$etag ?? ''">
            <x-slot:line>{{ $name }}</x-slot:line>
            <input type="hidden" name="{{ $field }}[]" value="">
            <fieldset>
                <legend class="form-label">Certifications earned</legend>
                @foreach ($certifications as $certification)
                    <label class="form-check">
                        <input class="form-check-input" type="checkbox" name="{{ $field }}[]" value="{{ $certification->id }}" @checked(in_array($certification->id, $shown, true))>
                        <span class="form-check-label">{{ $certification->name }}</span>
                    </label>
                @endforeach
            </fieldset>
        </x-modal-page>
    @endif
</x-dynamic-component>
