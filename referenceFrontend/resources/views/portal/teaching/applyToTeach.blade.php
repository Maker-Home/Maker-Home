{{--
    Interested in teaching a course (App\Http\Controllers\Portal\Teaching\ShowApplyToTeach, EVT-41,
    POR-12), a page of its own made for a phone (<x-modal-page>). Course, a dropdown ($choices,
    App\Support\Portal\CourseToTeach) in two groups, "Need teachers" and "Other courses", a group with no
    course left out; a course that cannot be chosen is drawn disabled, and where none can be, the dropdown
    is drawn disabled with a sentence that says so. $chosen is chosen at the start, and
    what was chosen comes back after a refusal. What you know about it, required, and Submit. A refusal is
    drawn at the top in the server's words and at its field, what was typed kept. $idempotencyKey is the
    key the form sends, so a second press applies once.
--}}
@use('App\Support\Admin\IdempotencyKeys')
@php
    $courseFault = $faults->fieldFor($form, 'courseId');
    $picked = $faults->form === $form ? (string) old('courseId', $chosen) : $chosen;
    $groups = array_filter([
        'Need teachers' => array_values(array_filter($choices, static fn ($choice): bool => $choice->needsTeachers)),
        'Other courses' => array_values(array_filter($choices, static fn ($choice): bool => ! $choice->needsTeachers)),
    ]);
    $none = array_filter($choices, static fn ($choice): bool => ! $choice->disabled) === [];
@endphp
<x-layouts.portal :title="$title" width="reading">
    <x-modal-page :title="$title" id="applyToTeach" testid="applyToTeachForm" save="Submit"
                  :back="$back" :action="$action" :refusal="$faults->refusalFor($form)">
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <div class="mb-3">
            <label class="form-label required" for="applyToTeach-courseId">Course</label>
            <select @class(['form-select', 'is-invalid' => $courseFault !== null]) id="applyToTeach-courseId" name="courseId" required @disabled($none)
                    @if ($courseFault !== null) aria-invalid="true" @endif
                    @if ($none || $courseFault !== null) aria-describedby="{{ trim(($none ? 'applyToTeach-courseId-hint ' : '').($courseFault !== null ? 'applyToTeach-courseId-error' : '')) }}" @endif data-testid="applyCourse">
                <option value="" @selected($picked === '')>Choose a course</option>
                @foreach ($groups as $groupLabel => $group)
                    <optgroup label="{{ $groupLabel }}">
                        @foreach ($group as $choice)
                            <option value="{{ $choice->id }}" @selected($picked === $choice->id) @disabled($choice->disabled)>{{ $choice->label }}</option>
                        @endforeach
                    </optgroup>
                @endforeach
            </select>
            @if ($none)
                <div class="form-hint" id="applyToTeach-courseId-hint" data-testid="noCourseToTeach">{{ \App\Support\Portal\CourseToTeach::NONE }}</div>
            @endif
            @if ($courseFault !== null)
                <div class="invalid-feedback" id="applyToTeach-courseId-error">{{ $courseFault }}</div>
            @endif
        </div>
        @include('admin.shared.field', ['form' => $form, 'field' => 'note', 'name' => 'note', 'label' => 'What you know about it', 'type' => 'textarea', 'required' => true])
    </x-modal-page>
</x-layouts.portal>
