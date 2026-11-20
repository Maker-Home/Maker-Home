{{--
    A class's picture on the event's forms, in place of a general event's picture field: a class has no
    description and no picture of its own, both are its course's. For each course in $classCourses, the
    course's picture drawn small from the admin's address of it, where it has one, and the line that they
    are set on the course, with Edit the course, a link to the course's form, drawn disabled with the kit's
    sentence for a person who may not change courses. Each entry is a course: `id`, `name`, `picture` (a
    CoursePicture, or null for none or where the course could not be read) and `when`, the choice of the
    form's course it is shown for (data-mh-shown-when, public/assets/formFits.js), or null where the course
    is known as the form is drawn. With script off every entry is drawn.
--}}
@use('App\ApiClient\PermissionKey')
@inject('access', 'App\Services\Admin\CurrentPerson')
@php
    $mayEditCourse = $access->holds(PermissionKey::EventsCourseManage);
@endphp
@foreach ($classCourses as $entry)
    <div class="mb-3" data-testid="classPicture"@if ($entry['when'] !== null) data-mh-shown-when="{{ $entry['when'] }}"@endif>
        <span class="form-label d-block">Description and picture</span>
        @if ($entry['picture'] !== null)
            <img class="mh-event-picture mh-event-picture--thumb mb-2" src="{{ route('admin.courses.picture', ['courseId' => $entry['id'], 'coursePictureId' => $entry['picture']->id]) }}" width="{{ $entry['picture']->width }}" height="{{ $entry['picture']->height }}" alt="{{ $entry['name'] }}" loading="lazy" data-testid="classCoursePicture">
        @endif
        <p class="form-hint mt-0 mb-2" data-testid="classPictureLine">A class's description and picture are its course's. Change them on the course.</p>
        <x-permitted-action :when="$mayEditCourse" label="Edit the course" testid="editClassCourse" small>
            <a class="btn btn-sm btn-outline-secondary" href="{{ route('admin.courses.edit', ['courseId' => $entry['id']]) }}" data-mh-modal data-mh-page data-testid="editClassCourse">Edit the course</a>
        </x-permitted-action>
    </div>
@endforeach
