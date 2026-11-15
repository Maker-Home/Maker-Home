{{--
    One course (App\Http\Controllers\Admin\Courses\ShowCourse, EVT-1, EVT-5, AGE-4), as readCourse answers
    it, retired or not. It leads with its actions for a person who may manage courses ($mayManage): Edit,
    whose form opens in a modal, and Retire, behind a box that asks first. Beside it, the defaults it gives
    its classes, a default it does not give told apart from zero. Under its description, who may come to
    its classes: one question for each age band readCourse answers, with three plain choices, saved
    together; read only for a person who may not manage courses. After a refusal of those lines the
    questions are drawn as they were sent, so the line the API refused is marked on its own question.
--}}
@use('App\Http\Controllers\Admin\Courses\CourseInput')
@use('App\Http\Controllers\Admin\Courses\CourseWords')
@use('App\Http\Controllers\Admin\Courses\SetCourseAgeLines')
@php
    $linesForm = SetCourseAgeLines::FORM;
    $bands = array_map(static fn (\App\ApiClient\CourseAgeLine $line): array => [
        'fromAge' => $line->fromAge,
        'untilAge' => $line->untilAge,
        'line' => $line->line instanceof \BackedEnum ? $line->line->value : $line->line,
    ], $course->ageLines);
    $sent = old(CourseInput::AGE_LINES);
    $redrawn = $faults->form === $linesForm && is_array($sent);
    if ($redrawn) {
        $bands = [];
        foreach (array_values($sent) as $given) {
            $given = is_array($given) ? $given : [];
            $from = \App\Support\Admin\FormInput::wholeNumberOf(is_string($given['fromAge'] ?? null) ? $given['fromAge'] : '') ?? 0;
            $until = \App\Support\Admin\FormInput::wholeNumberOf(is_string($given['untilAge'] ?? null) ? $given['untilAge'] : '');
            $bands[] = ['fromAge' => $from, 'untilAge' => $until, 'line' => is_string($given['line'] ?? null) ? $given['line'] : ''];
        }
    }
    $lineFault = static fn (int $place): ?string => $faults->fieldFor($linesForm, CourseInput::AGE_LINES.'.'.$place.'.fromAge')
        ?? $faults->fieldFor($linesForm, CourseInput::AGE_LINES.'.'.$place.'.line');
    $description = rtrim($course->description, "\n");
@endphp
<x-layouts.admin :title="$course->name">
    <x-page-header :title="$course->name" :back="route('admin.courses.index')" back-label="Courses">
        @if ($course->retiredAt !== null)
            <span class="badge bg-secondary-lt" data-testid="retired">Retired</span> It is offered to no new class. The classes made from it keep its name.
        @else
            Changing this course changes no class already made from it: each class keeps what it took when it was made.
        @endif
        @if ($mayManage)
            <x-slot:actions>
                <a class="btn btn-primary" href="{{ route('admin.courses.edit', ['courseId' => $course->id]) }}" data-mh-modal data-testid="editCourse">Edit</a>
                @if ($course->retiredAt === null)
                    <x-confirm-action id="retireCourse" testid="retireCourse" label="Retire" title="Retire this course?" confirm="Retire it" method="delete"
                                      :action="route('admin.courses.retire', ['courseId' => $course->id])">
                        <p class="mb-0">It leaves the list of courses and is offered to no new class. The classes already made from it keep its name and everything they took from it.</p>
                    </x-confirm-action>
                @endif
            </x-slot:actions>
        @endif
    </x-page-header>
    @include('admin.shared.done')
    @include('admin.shared.formRefusal', ['form' => 'retire'])
    <x-split>
        <x-slot:side>
            <x-card title="What its classes start from" id="defaultsTitle" testid="defaults">
                <dl class="row mb-0">
                    <dt class="col-7">A member's price</dt><dd class="col-5" data-testid="memberPrice">{{ CourseWords::price($course->memberPrice) }}</dd>
                    <dt class="col-7">A nonmember's price</dt><dd class="col-5" data-testid="nonmemberPrice">{{ CourseWords::price($course->nonmemberPrice) }}</dd>
                    <dt class="col-7">Materials fee</dt><dd class="col-5" data-testid="materialsFee">{{ CourseWords::fee($course->materialsFee) }}</dd>
                    <dt class="col-7">Length of a meeting</dt><dd class="col-5" data-testid="length">{{ CourseWords::length($course->lengthSeconds) }}</dd>
                    <dt class="col-7">Seats</dt><dd class="col-5" data-testid="seats">{{ CourseWords::seats($course->seats) }}</dd>
                    <dt class="col-7">Made</dt><dd class="col-5"><x-moment :at="$course->createdAt" /></dd>
                    <dt class="col-7">Last changed</dt><dd class="col-5"><x-moment :at="$course->updatedAt" /></dd>
                    @if ($course->retiredAt !== null)
                        <dt class="col-7">Retired</dt><dd class="col-5"><x-moment :at="$course->retiredAt" /></dd>
                    @endif
                </dl>
            </x-card>
        </x-slot:side>
        <x-card title="About it" id="aboutTitle" testid="description">
            @if ($description === '')
                <p class="text-secondary mb-0">No description yet.</p>
            @else
                <p class="mb-0">
                    @foreach (explode("\n", $description) as $line)
                        {{ $line }}@if (! $loop->last)<br>@endif
                    @endforeach
                </p>
            @endif
        </x-card>
        <x-card title="Who may come, by age" id="ageLinesTitle" testid="ageLines" class="mt-3">
            <p class="text-secondary">For each age band, whether a person of that age may come to its classes. A class made from it takes these as its own.</p>
            @if ($mayManage)
                @include('admin.shared.formRefusal', ['form' => $linesForm])
                <form method="post" action="{{ route('admin.courses.ageLines', ['courseId' => $course->id]) }}" data-testid="ageLinesForm">
                    @csrf
                    @method('PUT')
                    @foreach ($bands as $place => $band)
                        @php($fault = $lineFault($place))
                        <input type="hidden" name="{{ CourseInput::AGE_LINES }}[{{ $place }}][fromAge]" value="{{ $band['fromAge'] }}">
                        <input type="hidden" name="{{ CourseInput::AGE_LINES }}[{{ $place }}][untilAge]" value="{{ $band['untilAge'] }}">
                        <x-choices :name="CourseInput::AGE_LINES.'['.$place.'][line]'" :id="'ageLine-'.$place" :label="CourseWords::band($band['fromAge'], $band['untilAge'])"
                                   :choices="CourseWords::LINES" :value="$band['line']" :class="$fault !== null ? 'mb-3 is-invalid' : 'mb-3'"
                                   :aria-describedby="$fault !== null ? 'ageLine-'.$place.'-error' : null" data-testid="ageLine-{{ $place }}" />
                        @if ($fault !== null)
                            <div class="invalid-feedback d-block mb-3" id="ageLine-{{ $place }}-error">{{ $fault }}</div>
                        @endif
                    @endforeach
                    @if ($redrawn)
                        <p class="text-secondary small">These are the bands as they were sent. <a href="{{ route('admin.courses.show', ['courseId' => $course->id]) }}">Draw the questions again from the bands as they are set now</a>.</p>
                    @endif
                    <button type="submit" class="btn btn-primary">Save who may come</button>
                </form>
            @else
                <dl class="row mb-0">
                    @foreach ($bands as $band)
                        <dt class="col-6">{{ CourseWords::band($band['fromAge'], $band['untilAge']) }}</dt>
                        <dd class="col-6">{{ CourseWords::line($band['line']) }}</dd>
                    @endforeach
                </dl>
            @endif
        </x-card>
    </x-split>
</x-layouts.admin>
