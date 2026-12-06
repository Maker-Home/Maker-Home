{{--
    "Courses you teach" on the page of classes (App\Services\Portal\TeachingBoard, CERT-11, POR-12), drawn
    where the person is on a course's list of instructors. $taught is the refusal of its read, drawn in its
    place, or its rows (App\Support\Portal\TaughtCourse): each course by name, which opens the course's page in
    the modal, where its instructors read its reviews (EVT-47), "Active" or "Not active",
    and one small button, Mark not active or Mark active, one press with no "are you sure", which sends
    `active` as 0 or 1 (App\Http\Controllers\Portal\Teaching\ChangeActive), with an empty version tag: the
    person is given no row of the course's list of instructors, so the server asks none. Beside it, Edit the course,
    which opens the page of the course's description and picture in the modal and whose save redraws
    the board (App\Http\Controllers\Portal\Teaching\ShowCourseText), drawn disabled where the course
    answers that the person is not on its list of instructors.
--}}
@use('App\Http\Controllers\Portal\Teaching\ChangeActive')
@use('App\Support\Api\ShownRefusal')
<x-card title="Courses you teach" id="coursesYouTeachTitle" testid="coursesYouTeach" level="3" flush>
    @if ($taught instanceof ShownRefusal)
        <div class="card-body" data-testid="coursesYouTeachRefused"><x-refusal :refusal="$taught" /></div>
    @else
        <div class="list-group list-group-flush">
            @foreach ($taught as $course)
                <div class="list-group-item d-flex flex-wrap align-items-center gap-2" data-testid="taughtCourse">
                    <div class="flex-fill">
                        <a class="d-block fw-bold" href="{{ $course->page }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Portal\Classes\ShowClasses::BOARD }}" data-testid="taughtCoursePage">{{ $course->name }}</a>
                        @if ($course->active)
                            <x-status tone="success" data-testid="courseActive">Active</x-status>
                        @else
                            <x-status tone="neutral" data-testid="courseNotActive">Not active</x-status>
                        @endif
                    </div>
                    <form method="post" action="{{ $course->change }}" data-mh-target="{{ \App\Http\Controllers\Portal\Classes\ShowClasses::BOARD }}">
                        @csrf
                        <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), ChangeActive::FORM, null)" />
                        @method('PATCH')
                        <input type="hidden" name="{{ ChangeActive::ACTIVE }}" value="{{ $course->active ? '0' : '1' }}">
                        <x-button small :testid="$course->active ? 'markNotActive' : 'markActive'">{{ $course->active ? 'Mark not active' : 'Mark active' }}</x-button>
                    </form>
                    <x-permitted-action :when="$course->editable" label="Edit the course" testid="editTaughtCourse" small :words="\App\Http\Controllers\Portal\Teaching\ShowCourseText::ONLY_INSTRUCTORS">
                        <x-button small :href="$course->edit" modal :target="\App\Http\Controllers\Portal\Classes\ShowClasses::BOARD" testid="editTaughtCourse">Edit the course</x-button>
                    </x-permitted-action>
                </div>
            @endforeach
        </div>
    @endif
</x-card>
