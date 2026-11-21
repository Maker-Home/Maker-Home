{{--
    A new course (App\Http\Controllers\Admin\Courses\ShowCreateCourse, EVT-1): a form's own page
    (<x-modal-page>), which the list of courses opens in a modal and which is a page of its own with
    script off. $idempotencyKey is the key the form sends, so a second press makes no second course;
    $currency is the organization's currency, which its prices are typed in; $taxChoices the tax classes the
    lines of every class of it are offered (App\Http\Controllers\Admin\Courses\CourseTaxClasses::choices()),
    each drawn at the class of its type. After the fields, its picture
    (admin.courses.pictureFields), not required, so the form is sent as a file; a refusal of the picture
    alone is drawn beside the field and not above the form.
--}}
@use('App\Http\Controllers\Admin\Events\EventPictureInput')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $refusal = $faults->refusalFor('course');
@endphp
<x-layouts.admin title="New course" width="reading">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/camera.js?v={{ (int) filemtime(public_path('assets/camera.js')) }}" defer></script>
    </x-slot:scripts>
    @include('admin.shared.done')
    <x-modal-page title="New course" id="courseNew" testid="courseForm" save="Create the course" files
                  :back="route('admin.courses.index')" :action="route('admin.courses.store')"
                  :refusal="EventPictureInput::isOfThePicture($refusal) ? null : $refusal">
        <x-slot:line>What it is, who can attend, and what every class of it starts from.</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @include('admin.courses.fields', ['course' => null, 'taxChoices' => $taxChoices])
        @include('admin.courses.pictureFields', ['course' => null, 'form' => 'course', 'pictureAddress' => null])
    </x-modal-page>
</x-layouts.admin>
