{{--
    Interested in teaching a course (App\Http\Controllers\Portal\Teaching\ShowApplyToTeach, EVT-41,
    POR-12), a page of its own made for a phone (<x-modal-page>). Course, a dropdown ($choices,
    App\Support\Portal\CourseToTeach) in two groups, "Need teachers" and "Other courses", a group with no
    course left out; a course that cannot be chosen is drawn disabled, and where none can be, the dropdown
    is drawn disabled with a sentence that says so. $chosen is chosen at the start, and
    what was chosen comes back after a refusal. What you know about it, required, and Send. A refusal is
    drawn at the top in the server's words and at its field, what was typed kept. $idempotencyKey is the
    key the form sends, so a second press applies once.
--}}
@use('App\Support\Admin\IdempotencyKeys')
@php
    $picked = $faults->form === $form ? (string) old('courseId', $chosen) : $chosen;
    $groups = array_filter([
        'Need teachers' => array_values(array_filter($choices, static fn ($choice): bool => $choice->needsTeachers)),
        'Other courses' => array_values(array_filter($choices, static fn ($choice): bool => ! $choice->needsTeachers)),
    ]);
    $none = array_filter($choices, static fn ($choice): bool => ! $choice->disabled) === [];
@endphp
<x-layouts.portal :title="$title" width="reading">
    <x-modal-page :title="$title" id="applyToTeach" testid="applyToTeachForm" save="Send"
                  :back="$back" :action="$action" :refusal="$faults->refusalFor($form)">
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <x-field :form="$form" :faults="$faults" field="courseId" id="applyToTeach-courseId" label="Course" type="select" required :disabled="$none" testid="applyCourse"
                 :hint="$none ? \App\Support\Portal\CourseToTeach::NONE : null">
            <option value="" @selected($picked === '')>Choose a course</option>
            @foreach ($groups as $groupLabel => $group)
                <optgroup label="{{ $groupLabel }}">
                    @foreach ($group as $choice)
                        <option value="{{ $choice->id }}" @selected($picked === $choice->id) @disabled($choice->disabled)>{{ $choice->label }}</option>
                    @endforeach
                </optgroup>
            @endforeach
        </x-field>
        <x-field :form="$form" :faults="$faults" field="note" label="What you know about it" type="textarea" required />
    </x-modal-page>
</x-layouts.portal>
