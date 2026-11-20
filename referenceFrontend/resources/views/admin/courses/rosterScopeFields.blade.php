{{--
    Under a course's roster type on its forms (App\Http\Controllers\Admin\Courses\CourseInput): its roster
    scope, whom its classes' instructors see, a choice of the two (App\Support\Events\RosterScopeWords), a
    new course starting on the first; then the fields its instructors can edit for their students, the
    list as it stands with Remove on each, and Add field, a tick for each field not listed: the private
    photo, the date of birth, the emergency contact and each of the organization's fields in use, by name
    ($editableFields, App\Services\Admin\Events\EditableFieldChoices::offered()). A field whose
    permission the person lacks is drawn disabled with the kit's sentence. Both are drawn disabled, and
    never sent, for a person who may not manage courses ($mayManage false). A refusal of either is drawn
    beside it in the server's words. $course is the course they start from, or null for a new one; $form
    the form's name; $faults what the last press left, from which a refused form is drawn again as it was
    sent.
--}}
@use('App\Http\Controllers\Admin\Courses\CourseInput')
@use('App\Support\Events\EditableFieldWords')
@use('App\Support\Events\RosterScopeWords')
@php
    $refused = $faults->form === $form;
    $listOff = ! $mayManage;
    $scopeChosen = $refused && is_string(old(CourseInput::ROSTER_SCOPE)) ? old(CourseInput::ROSTER_SCOPE) : RosterScopeWords::value($course?->rosterScope ?? 'registered');
    $scopeFault = $faults->fieldFor($form, CourseInput::ROSTER_SCOPE);
    $tokens = static fn (mixed $sent): array => array_values(array_filter((array) $sent, 'is_string'));
    $listed = $refused && old(CourseInput::EDITABLE_SENT) === '1'
        ? $tokens(old(CourseInput::EDITABLE_KEPT, []))
        : array_map(static fn (\App\ApiClient\EditableField $item): string => EditableFieldWords::token($item), $course?->instructorEditableFields ?? []);
    $removed = $refused ? $tokens(old(CourseInput::EDITABLE_REMOVED, [])) : [];
    $added = $refused ? $tokens(old(CourseInput::EDITABLE_ADDED, [])) : [];
    $choices = $editableFields['choices'];
    $refusal = $faults->refusalFor($form);
    $editableFault = null;
    foreach ($refusal?->fields ?? [] as $field => $words) {
        if ($field === CourseInput::EDITABLE || str_starts_with($field, CourseInput::EDITABLE.'.')) {
            $editableFault = $words;
            break;
        }
    }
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
<fieldset class="mb-3" data-testid="courseEditableFields" @disabled($listOff)>
    <legend class="form-label">Fields instructors can edit</legend>
    <input type="hidden" name="{{ CourseInput::EDITABLE_SENT }}" value="1">
    @forelse ($listed as $token)
        <div class="d-flex align-items-center justify-content-between gap-2 mb-1" data-testid="editableField">
            <input type="hidden" name="{{ CourseInput::EDITABLE_KEPT }}[]" value="{{ $token }}">
            <span>{{ EditableFieldWords::name($token, $choices) }}</span>
            <label class="form-check mb-0">
                <input class="form-check-input" type="checkbox" name="{{ CourseInput::EDITABLE_REMOVED }}[]" value="{{ $token }}" data-testid="removeEditableField" @checked(in_array($token, $removed, true))>
                <span class="form-check-label">Remove</span>
            </label>
        </div>
    @empty
        <p class="text-secondary mb-1" data-testid="noEditableFields">None. Instructors edit no field of their students.</p>
    @endforelse
    @php($offered = array_diff_key($choices, array_flip($listed)))
    @if ($offered !== [])
        <div class="mt-2" data-testid="addEditableField">
            <div class="form-label mb-1">Add field</div>
            @foreach ($offered as $token => $name)
                @php($allowed = $editableFields['allowed'][$token] ?? false)
                <label class="form-check">
                    <input class="form-check-input" type="checkbox" name="{{ CourseInput::EDITABLE_ADDED }}[]" value="{{ $token }}" data-testid="addEditableFieldChoice" @checked($allowed && in_array($token, $added, true)) @disabled(! $allowed)>
                    <span class="form-check-label">{{ $name }}@if (! $allowed) <span class="text-secondary">({{ \App\Support\Kit\NoPermission::WORDS }})</span>@endif</span>
                </label>
            @endforeach
        </div>
    @endif
    @if ($editableFault !== null)
        <div class="invalid-feedback d-block" data-testid="editableFieldsRefused">{{ $editableFault }}</div>
    @endif
    <div class="form-hint">{{ $mayManage ? 'What this course\'s instructors can set for their students.' : \App\Support\Kit\NoPermission::WORDS }}</div>
    @if ($editableFields['refusal'] !== null)
        <x-refusal :refusal="$editableFields['refusal']" />
    @endif
</fieldset>
