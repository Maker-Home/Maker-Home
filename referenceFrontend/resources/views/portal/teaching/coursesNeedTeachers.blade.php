{{--
    "Courses that need teachers" on the Teaching page (App\Services\Portal\TeachingBoard, EVT-41, POR-12),
    drawn for every person signed in: under About teaching for a person who teaches nothing, at the foot
    for one who teaches. $needed is the refusal of its read, drawn in its place, or its cards
    (App\Support\Portal\CourseNeedingTeachers), each drawn with the parts of a course on the page of
    classes: the mark, the name, the start of the description, and on the right one small button. A course
    applied for is marked "Waiting for an answer" and has no button; one the person is on the list of and
    not active offers Mark active, one press; one they may apply for offers I can teach that!, a link to its
    form, which opens in the modal; any other draws I can teach that! disabled. With none, "No courses need
    teachers now".
--}}
@use('App\Enums\CalendarTone')
@use('App\Http\Controllers\Portal\Teaching\ChangeActive')
@use('App\Support\Api\ShownRefusal')
@use('App\Support\Portal\CourseNeedingTeachers')
<x-card title="Courses that need teachers" id="coursesNeedTeachersTitle" testid="coursesNeedTeachers" flush>
    @if ($needed instanceof ShownRefusal)
        <div class="card-body" data-testid="coursesNeedTeachersRefused"><x-refusal :refusal="$needed" /></div>
    @elseif ($needed === [])
        <div class="card-body"><x-empty icon="calendar-event" testid="noCoursesNeedTeachers">No courses need teachers now</x-empty></div>
    @else
        <div class="list-group list-group-flush">
            @foreach ($needed as $course)
                <div class="list-group-item d-flex flex-wrap justify-content-between align-items-start gap-3" data-testid="courseNeedsTeachers">
                    <span class="d-flex flex-column align-items-start gap-1">
                        <span class="{{ CalendarTone::Teaching->classes() }}">{{ $course->mark }}</span>
                        <span class="fw-bold" data-testid="courseNeedsTeachersName">{{ $course->name }}</span>
                        @if ($course->start !== '')
                            <span class="text-secondary" data-testid="courseNeedsTeachersStart">{{ $course->start }}</span>
                        @endif
                    </span>
                    <span class="d-flex flex-column align-items-end gap-2">
                        @if ($course->waiting)
                            <span class="badge bg-warning-lt" data-testid="applicationWaiting">{{ CourseNeedingTeachers::WAITING }}</span>
                        @elseif ($course->markActive !== null)
                            <form method="post" action="{{ $course->markActive }}" data-mh-target="{{ \App\Http\Controllers\Portal\Teaching\ShowTeaching::BOARD }}">
                                @csrf
                                <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), ChangeActive::FORM, null)" />
                                @method('PATCH')
                                <input type="hidden" name="{{ ChangeActive::ACTIVE }}" value="1">
                                <button type="submit" class="btn btn-sm btn-outline-secondary" data-testid="needMarkActive">Mark active</button>
                            </form>
                        @else
                            <x-permitted-action :when="$course->apply !== null" :label="CourseNeedingTeachers::APPLY" testid="applyToTeach" small>
                                <a class="btn btn-sm btn-primary" href="{{ $course->apply }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Portal\Teaching\ShowTeaching::BOARD }}" data-testid="applyToTeach">{{ CourseNeedingTeachers::APPLY }}</a>
                            </x-permitted-action>
                        @endif
                    </span>
                </div>
            @endforeach
        </div>
    @endif
</x-card>
