{{--
    Edit age rules, on the Age rules card of a tool's or an area's page (App\Http\Controllers\Admin\Places\
    ShowAgeLines, AGE-4, PRM-13): $place is the tool or the area, as read. One row for each band the read
    gave, named as a course's rows name it, with the three settings as choices, each labelled with who it
    lets in or shuts out, so a choice shows what it does before Save. Each row is named by the age its band
    starts at, and carries the place's own line as the form was drawn from it, so a save from a form drawn
    before someone else changed them sends nothing (SetAgeLines). A row starts from the place's own line,
    or from what was chosen for that same band where the last sending was refused. Where the API answered
    that an area above sets the band's line in force, the row says so under it. An area's form says under
    its title that its rules hold for everything inside it. Save sends every row whole. A refusal of one
    band is drawn beside its row, and any other above the rows, each in the server's words. It is a form's
    own page (<x-modal-page>): the place's page opens it in a modal.
--}}
@use('App\ApiClient\HardwareLocationType')
@use('App\Http\Controllers\Admin\Courses\CourseWords')
@use('App\Http\Controllers\Admin\Places\SetAgeLines')
@use('App\Support\Admin\PlaceAgeWords')
@use('App\Support\Admin\PlaceWords')
@php
    $routes = PlaceWords::routes($place->type);
    $form = SetAgeLines::FORM;
    $field = SetAgeLines::FIELD;
    $sent = $faults->form === $form ? old($field) : null;
@endphp
<x-layouts.admin title="Edit age rules" width="reading">
    <x-modal-page :title="'Age rules of '.$place->name" id="ageLinesForm" testid="ageLinesForm" save="Save" method="put"
                  :back="route($routes.'show', ['placeId' => $place->id])" :action="route($routes.'ageLines.set', ['placeId' => $place->id])"
                  :refusal="$faults->refusalFor($form)">
        @if ($place->type === HardwareLocationType::Area)
            <x-slot:line>These rules hold for every tool and area inside {{ $place->name }}.</x-slot:line>
        @endif
        @foreach ($place->ageLines ?? [] as $band)
            @php
                $at = $band->fromAge;
                $chosen = is_array($sent) && is_string($sent[$at][SetAgeLines::LINE] ?? null) ? $sent[$at][SetAgeLines::LINE] : PlaceAgeWords::value($band->line);
                $fault = $faults->fieldFor($form, $field.'.'.$at.'.fromAge') ?? $faults->fieldFor($form, $field.'.'.$at.'.'.SetAgeLines::LINE);
                $name = CourseWords::band($band->fromAge, $band->untilAge);
            @endphp
            <div class="mb-3" data-testid="ageLineRow">
                <input type="hidden" name="{{ $field }}[{{ $at }}][{{ SetAgeLines::DRAWN }}]" value="{{ PlaceAgeWords::value($band->line) }}">
                <div class="form-label" aria-hidden="true">{{ $name }}</div>
                <x-choices :name="$field.'['.$at.']['.SetAgeLines::LINE.']'" :id="$form.'-band-'.$at" :label="$name" :choices="PlaceAgeWords::CHOICES" :value="$chosen" stacked data-testid="ageLineChoices" />
                @if ($band->lineInForceFrom !== null)
                    <div class="form-hint" data-testid="ageLineFromAbove">{{ $band->lineInForceFrom->name }} sets “{{ PlaceAgeWords::inForce($band->lineInForce) }}” for this age, which holds here whatever is chosen.</div>
                @endif
                @if ($fault !== null)
                    <div class="invalid-feedback d-block" data-testid="ageLineFault">{{ $fault }}</div>
                @endif
            </div>
        @endforeach
    </x-modal-page>
</x-layouts.admin>
