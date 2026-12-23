{{--
    Set program, a form's own page that names the program a suggestion is for, and its area (EVT-17).
    $suggestion is the suggestion, $programs the programs to choose from or the refusal of their read, and
    $areas the areas or their refusal, which draws Area disabled with the kit's sentence; the suggestion's own
    area starts chosen, and the area is sent only where it changed. A refusal is drawn at the top in the
    server's words and at the program where it names it, with the choice kept.
--}}
@use('App\Http\Controllers\Admin\Demand\SetProgram')
@use('App\Http\Controllers\Admin\Demand\ShowSetProgram')
@use('App\Support\Api\ShownRefusal')
@php
    $form = SetProgram::FORM;
    $chosen = $faults->form === $form && is_string(old('programId')) ? old('programId') : '';
    $areaNow = $suggestion->suggestion?->area?->id ?? '';
@endphp
<x-layouts.admin :title="ShowSetProgram::TITLE" width="reading">
    <x-modal-page operation="changeSessionRequest" :title="ShowSetProgram::TITLE" id="setProgram" testid="setProgramForm" save="Set program" method="patch"
                  :back="route('admin.demand.suggestions')" :action="route('admin.demand.suggestions.program.set', ['sessionRequestId' => $suggestion->id])"
                  :refusal="$faults->refusalFor($form)" :etag="\App\Support\Admin\RecordTags::forForm(request(), $form, $suggestion->etag)">
        <x-slot:line>{{ $suggestion->suggestion?->name }}</x-slot:line>
        @if ($programs instanceof ShownRefusal)
            <x-refusal :refusal="$programs" />
        @else
            <x-field :form="$form" :faults="$faults" field="programId" label="Program" type="select" required>
                <option value="">Choose a program</option>
                @foreach ($programs as $program)
                    <option value="{{ $program->id }}" @selected($chosen === $program->id)>{{ $program->name }}</option>
                @endforeach
            </x-field>
        @endif
        <input type="hidden" name="{{ SetProgram::AREA_WAS }}" value="{{ $areaNow }}">
        <x-field :form="$form" :faults="$faults" field="areaId" label="Area" type="select" testid="setProgramArea" :value="$areaNow"
                 :options="['' => 'No area', ...($areas instanceof ShownRefusal ? [] : collect($areas)->mapWithKeys(static fn ($area): array => [$area->id => $area->name])->all())]"
                 :no-permission="$areas instanceof ShownRefusal" />
    </x-modal-page>
</x-layouts.admin>
