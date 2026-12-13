{{--
    Under a course's roster type on its forms (App\Http\Controllers\Admin\Courses\CourseInput): its roster
    scope, whom its classes' instructors see, a choice of the two (App\Support\Events\RosterScopeWords), a
    new course starting on the first; then the fields its instructors can edit for their students, a line of
    pills (<x-pills-field>): each field listed a pill with its remove mark, "None" while there is none, and
    "+ Add a field", which searches by name the fields the person may add (admin.picks.courseFields): the
    private photo, the date of birth, the emergency contact and each of the organization's fields in use
    ($editableFields, App\Services\Admin\Events\EditableFieldChoices::offered()). The kit draws no pill
    apart, so the whole line is drawn as one the person may not change, with the kit's sentence, where any
    field listed is one whose permission the person lacks, and its add control is drawn disabled with that
    sentence where they may add none. Both are drawn disabled, and never sent, for a person who may not
    manage courses ($mayManage false). A refusal of either is drawn beside it in the server's words, and a
    refusal of the organization's fields under the line. $course is the course they start from, or null for
    a new one; $form the form's name; $faults what the last press left, from which a refused form is drawn
    again as it was sent.
--}}
@use('App\Http\Controllers\Admin\Courses\CourseInput')
@use('App\Support\Events\EditableFieldWords')
@use('App\Support\Events\RosterScopeWords')
@inject('editablePerson', 'App\Services\Admin\CurrentPerson')
@php
    $refused = $faults->form === $form;
    $scopeChosen = $refused && is_string(old(CourseInput::ROSTER_SCOPE)) ? old(CourseInput::ROSTER_SCOPE) : RosterScopeWords::value($course?->rosterScope ?? 'registered');
    $scopeFault = $faults->fieldFor($form, CourseInput::ROSTER_SCOPE);
    $choices = $editableFields['choices'];
    $listed = array_map(static fn (\App\ApiClient\EditableField $item): string => EditableFieldWords::token($item), $course?->instructorEditableFields ?? []);
    $chosen = array_map(static fn (string $token): array => ['id' => $token, 'name' => EditableFieldWords::name($token, $choices)], $listed);
    $listOff = ! $mayManage || array_filter($listed, static fn (string $token): bool => ! $editablePerson->mayCall(EditableFieldWords::operation($token))) !== [];
    $addWhyOff = in_array(true, $editableFields['allowed'], true) ? null : \App\Support\Kit\NoPermission::WORDS;
@endphp
@if ($course !== null)
    <input type="hidden" name="{{ CourseInput::DRAWN }}[{{ CourseInput::ROSTER_SCOPE }}]" value="{{ RosterScopeWords::value($course->rosterScope) }}">
    <input type="hidden" name="{{ CourseInput::DRAWN }}[{{ CourseInput::EDITABLE }}]" value="{{ implode(' ', array_map(static fn (\App\ApiClient\EditableField $item): string => EditableFieldWords::token($item), $course->instructorEditableFields)) }}">
@endif
<div class="mb-3" data-testid="courseRosterScope">
    <x-choices :name="CourseInput::ROSTER_SCOPE" :id="$form.'-rosterScope'" label="Roster scope" :value="$scopeChosen" :choices="RosterScopeWords::CHOICES" :disabled="! $mayManage" />
    @if ($scopeFault !== null)
        <div class="invalid-feedback d-block" data-testid="rosterScopeRefused">{{ $scopeFault }}</div>
    @endif
    <div class="form-hint">{{ $mayManage ? 'Whom this course\'s instructors see and search.' : \App\Support\Kit\NoPermission::WORDS }}</div>
</div>
<x-pills-field :form="$form" :faults="$faults" :field="CourseInput::EDITABLE" :name="CourseInput::EDITABLE" label="Fields instructors can edit" :chosen="$chosen"
               :search="route('admin.picks.courseFields')" add-label="+ Add a field" :no-permission="$listOff" :add-why-off="$addWhyOff"
               hint="What this course's instructors can set for their students." testid="courseEditableFields">
    <input type="hidden" name="{{ CourseInput::EDITABLE_SENT }}" value="1" @disabled($listOff)>
    @if ($editableFields['refusal'] !== null)
        <x-refusal :refusal="$editableFields['refusal']" />
    @endif
</x-pills-field>
