{{--
    A class's picture on the event's forms, in place of a general event's picture field: a class has no
    description and no picture of its own, both are its course's. For each course in $classCourses, the
    course's picture drawn small by <x-picture>, where it has one, and the line that they
    are set on the course, with Open the course, a link to the course's page, which is its form, drawn disabled with the kit's
    sentence for a person who may not change the course (changeCourse), whose form sets both. Each entry is a course: `id`, `name`, `picture` (a
    CoursePicture, or null for none or where the course could not be read) and `when`, the choice of the
    form's course it is shown for (data-mh-shown-when, public/assets/formFits.js), or null where the course
    is known as the form is drawn. With script off every entry is drawn.
--}}
@foreach ($classCourses as $entry)
    <div class="mb-3" data-testid="classPicture"@if ($entry['when'] !== null) data-mh-shown-when="{{ $entry['when'] }}"@endif>
        <span class="form-label d-block">Description and picture</span>
        <x-picture class="mh-event-picture mh-event-picture--thumb mb-2" :picture="$entry['picture']" :alt="$entry['name']" lazy testid="classCoursePicture" />
        <p class="form-hint mt-0 mb-2" data-testid="classPictureLine">A class's description and picture are its course's. Change them on the course.</p>
        <x-button small :href="route('admin.courses.show', ['courseId' => $entry['id']])" testid="editClassCourse" operation="changeCourse">Open the course</x-button>
    </div>
@endforeach
