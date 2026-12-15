{{--
    Under a program's roster type on its forms (App\Http\Controllers\Admin\Programs\ProgramInput): its roster
    scope, whom its classes' instructors see, a choice of the two (App\Support\Sessions\RosterScopeWords), a
    new program starting on the first; then the fields its instructors can edit for their students, a line of
    pills (<x-pills-field>): each field listed a pill with its remove mark, "None" while there is none, and
    "+ Add a field", which searches by name the fields the person may add (admin.picks.programFields): the
    private photo, the date of birth, the emergency contact and each of the organization's fields in use
    ($editableFields, App\Services\Admin\Sessions\EditableFieldChoices::offered()). The kit draws no pill
    apart, so the whole line is drawn as one the person may not change, with the kit's sentence, where any
    field listed is one whose permission the person lacks, and its add control is drawn disabled with that
    sentence where they may add none. Both are drawn disabled, and never sent, for a person who may not
    manage programs ($mayManage false). A refusal of either is drawn beside it in the server's words, and a
    refusal of the organization's fields under the line. $program is the program they start from, or null for
    a new one; $form the form's name; $faults what the last press left, from which a refused form is drawn
    again as it was sent.
--}}
@use('App\Http\Controllers\Admin\Programs\ProgramInput')
@use('App\Support\Sessions\EditableFieldWords')
@use('App\Support\Sessions\RosterScopeWords')
@inject('editablePerson', 'App\Services\Admin\CurrentPerson')
@php
    $refused = $faults->form === $form;
    $scopeChosen = $refused && is_string(old(ProgramInput::ROSTER_SCOPE)) ? old(ProgramInput::ROSTER_SCOPE) : RosterScopeWords::value($program?->rosterScope ?? 'registered');
    $scopeFault = $faults->fieldFor($form, ProgramInput::ROSTER_SCOPE);
    $choices = $editableFields['choices'];
    $listed = array_map(static fn (\App\ApiClient\EditableField $item): string => EditableFieldWords::token($item), $program?->instructorEditableFields ?? []);
    $chosen = array_map(static fn (string $token): array => ['id' => $token, 'name' => EditableFieldWords::name($token, $choices)], $listed);
    $listOff = ! $mayManage || array_filter($listed, static fn (string $token): bool => ! $editablePerson->mayCall(EditableFieldWords::operation($token))) !== [];
    $addWhyOff = in_array(true, $editableFields['allowed'], true) ? null : \App\Support\Kit\NoPermission::WORDS;
@endphp
@if ($program !== null)
    <input type="hidden" name="{{ ProgramInput::DRAWN }}[{{ ProgramInput::ROSTER_SCOPE }}]" value="{{ RosterScopeWords::value($program->rosterScope) }}">
    <input type="hidden" name="{{ ProgramInput::DRAWN }}[{{ ProgramInput::EDITABLE }}]" value="{{ implode(' ', array_map(static fn (\App\ApiClient\EditableField $item): string => EditableFieldWords::token($item), $program->instructorEditableFields)) }}">
@endif
<div class="mb-3" data-testid="programRosterScope">
    <x-choices :name="ProgramInput::ROSTER_SCOPE" :id="$form.'-rosterScope'" label="Roster scope" :value="$scopeChosen" :choices="RosterScopeWords::CHOICES" :disabled="! $mayManage"
               :hint="$mayManage ? 'Whom this program\'s instructors see and search.' : \App\Support\Kit\NoPermission::WORDS" />
    @if ($scopeFault !== null)
        <div class="invalid-feedback d-block" data-testid="rosterScopeRefused">{{ $scopeFault }}</div>
    @endif
</div>
<x-pills-field :form="$form" :faults="$faults" :field="ProgramInput::EDITABLE" :name="ProgramInput::EDITABLE" label="Fields instructors can edit" :chosen="$chosen"
               :search="route('admin.picks.programFields')" add-label="+ Add a field" :no-permission="$listOff" :add-why-off="$addWhyOff"
               hint="What this program's instructors can set for their students." testid="programEditableFields">
    <input type="hidden" name="{{ ProgramInput::EDITABLE_SENT }}" value="1" @disabled($listOff)>
    @if ($editableFields['refusal'] !== null)
        <x-refusal :refusal="$editableFields['refusal']" />
    @endif
</x-pills-field>
