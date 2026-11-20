{{--
    Edit the course, among a class's card's rare acts in its foot
    (App\Http\Controllers\Portal\Teaching\CourseTextEntry): a link that opens the page of the course's description and picture in the modal,
    whose save redraws the foot. $editCourse is the act, or null for a general event, which has none.
    Drawn disabled with the words that only the course's instructors can edit it where the person is not
    on the course's list of instructors.
--}}
@use('App\Http\Controllers\Portal\Teaching\ShowCourseText')
@if ($editCourse !== null)
    <div class="mh-teach__asks" data-testid="editCourseAct">
        <x-permitted-action :when="$editCourse['allowed']" label="Edit the course" testid="editCourse" small :words="ShowCourseText::ONLY_INSTRUCTORS">
            <a class="btn btn-sm btn-outline-secondary" href="{{ $editCourse['address'] }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Portal\Teaching\ShowTeachingCard::FOOT }}" data-testid="editCourse">Edit the course</a>
        </x-permitted-action>
    </div>
@endif
