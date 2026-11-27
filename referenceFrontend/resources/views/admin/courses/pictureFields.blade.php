{{--
    A course's picture on its forms (App\Http\Controllers\Admin\Courses\CoursePictureInput), after the
    fields: the picture it has, drawn small from $pictureAddress, the kit's one picture field
    (<x-photo-field>, with public/assets/camera.js, which the page loads), and, where it has one, the tick
    Remove the picture. $course is the course as readCourse answered it, or null for a new one; $form the
    form's name, whose refusal of the picture alone is drawn beside the field; $pictureAddress the address
    the page reads the picture at, or null where the course has none. The admin's forms and the member's
    side page of a course's description and picture draw this one part.
--}}
@use('App\Http\Controllers\Admin\Events\EventPictureInput')
@use('App\Support\Admin\Events\EventWords')
<div class="mb-3" data-testid="coursePictureFields">
    @if ($course?->picture !== null && $pictureAddress !== null)
        <img class="mh-event-picture mh-event-picture--thumb mb-2" src="{{ $pictureAddress }}" width="{{ $course->picture->width }}" height="{{ $course->picture->height }}" alt="{{ $course->name }}" data-testid="coursePictureNow">
    @endif
    <x-photo-field :id="$form.'-picture'" :name="EventPictureInput::FILE_FIELD" label="Picture" testid="coursePictureCamera" camera="environment" :picture="\App\Enums\PictureField::CoursePicture"
                   :error="$faults->fieldFor($form, EventPictureInput::FILE_FIELD)" />
    <div class="form-hint">Every class of the course shows this picture.</div>
    @if ($course?->picture !== null)
        <div class="mt-3">
            <x-field field="removePicture" :name="EventPictureInput::REMOVE_FIELD" :id="$form.'-removePicture'" :label="EventWords::REMOVE_PICTURE" type="checkbox" value="1" :checked="old(EventPictureInput::REMOVE_FIELD) === '1'" testid="removeCoursePicture" />
        </div>
    @endif
</div>
