{{--
    The form that makes an event (App\Http\Controllers\Admin\Events\ShowNewEvent, W-39 steps 1 and 2,
    W-54): its facts (admin.events.facts), its place (admin.events.place) and its date and time, the
    first meeting. It is a form's own page (<x-modal-page>): the list opens it in a modal, and it is a
    page of its own with script off.

    $from is the event it starts from, as readEvent answered it, or null: the form then names it,
    carries its id, and chooses nothing, so what is left empty is the server's to fill from it; started
    from a class, it draws the course's facts read only. $hold is Book an area: private and an area are
    chosen. $course is the course Schedule a class chose on a course's page, or null. $classCourse is the
    course of the class started from or scheduled, as readCourse answered it, whose facts, prices and seats
    are drawn read only and not asked, or a ShownRefusal, or null; $classTaxClasses its tax classes, drawn
    read only beside them (App\Http\Controllers\Admin\Courses\CourseTaxClasses::forClass()), or null. $taxChoices
    are the tax classes a general event's seat and materials fee are offered
    (App\Http\Controllers\Admin\Events\EventTaxClasses::choices()), or null where the form is for a class:
    each line starts at the class of its type, or, on Duplicate and for a person who may set them, as the
    event started from has it, and Advised by empty: the new event takes none of the classes of the event
    it starts from, so a person who may not set them is drawn the class of each line's type. $areas, $categories and $courses are what the API gave,
    or a ShownRefusal each; $idempotencyKey is the key the form sends, so a second press makes no second
    event, and $repeatKey the key its repeat is sent with. Under the times, how it repeats
    (admin.events.repeatFields), worded from the start as it was typed, so one Save makes a repeating
    event. A double booking is shown as a warning at the place and the times, with Save anyway beside
    Save (admin.events.doubleBooking). Last, its picture (EVT-42): the kit's one picture field
    (<x-photo-field>, with public/assets/camera.js), not required, so the form is sent as a file, for a
    general event alone. A class's description and picture are its course's: where the course is known as
    the form is drawn, the course's picture and the line that says so stand in the field's place
    (admin.events.classPicture), and where a course is chosen on the form, the field is shown while none
    is and each course's line while it is. A refusal
    of the picture alone is drawn beside the field and not above the form. Before it, where it is posted
    when it is published (admin.events.listings.choices, $listingChoices), but for Book an area, where
    $listingChoices is null.
--}}
@use('App\ApiClient\Course')
@use('App\ApiClient\EventPlaceType')
@use('App\ApiClient\EventRegistration')
@use('App\ApiClient\RefusalCode')
@use('App\Http\Controllers\Admin\Events\CreateEvent')
@use('App\Http\Controllers\Admin\Events\EventInput')
@use('App\Http\Controllers\Admin\Events\EventPictureInput')
@use('App\Http\Controllers\Admin\Events\EventTaxClasses')
@use('App\Support\Admin\IdempotencyKeys')
@inject('organization', 'App\Services\Admin\OrganizationTime')
@php
    $form = CreateEvent::FORM;
    $refusal = $faults->refusalFor($form);
    $doubleBooked = $refusal?->knownCode() === RefusalCode::AreaClash;
    $pictureOnly = EventPictureInput::isOfThePicture($refusal);
    $typedStart = $faults->form === $form && is_string(old('meetings.0.startsAt')) ? \App\Support\Admin\Events\RepeatStart::typed(old('meetings.0.startsAt'), $organization->zone()) : null;
    $title = $from !== null ? 'Duplicate the event' : ($hold ? 'Book an area' : 'New event');
    $values = $from !== null ? EventTaxClasses::values($from->course === null && ($taxChoices['mayTax'] ?? false) ? $from->taxClasses : null) : [
        'courseId' => $course ?? EventInput::NO_COURSE,
        'private' => $hold ? '1' : '0',
        'registration' => $hold ? EventRegistration::None->value : EventRegistration::Here->value,
        'waiverAsked' => '1',
        'place.type' => $hold ? EventPlaceType::Area->value : '',
        'waitlistMode' => $organization->organization()?->waitlistMode->value ?? '',
    ];
    $fromLabel = $from !== null ? 'Left unchosen, it is as in the event it starts from.' : null;
    $pictureWhen = null;
    $classCourses = [];
    if ($classCourse instanceof Course) {
        $classCourses[] = ['id' => $classCourse->id, 'name' => $classCourse->name, 'picture' => $classCourse->picture, 'when' => null];
    } elseif ($classCourse !== null) {
        $knownId = $from?->course->id ?? $course;
        $classCourses[] = ['id' => (string) $knownId, 'name' => $from?->course->name ?? '', 'picture' => null, 'when' => null];
    } else {
        $pictureWhen = 'courseId:'.($from !== null ? ' ' : '').EventInput::NO_COURSE;
        foreach ($courses instanceof \App\Support\Api\ShownRefusal ? [] : $courses as $offered) {
            $classCourses[] = ['id' => $offered->id, 'name' => $offered->name, 'picture' => $offered->picture, 'when' => 'courseId:'.$offered->id];
        }
    }
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/camera.js?v={{ (int) filemtime(public_path('assets/camera.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page :title="$title" id="newEvent" testid="eventForm" :save="$hold ? 'Book the area' : 'Create the event'" files
                  :back="$from !== null ? route('admin.events.show', ['eventId' => $from->id]) : route('admin.events.index')"
                  :action="route('admin.events.create')"
                  :refusal="$doubleBooked || $pictureOnly ? null : $refusal">
        <x-slot:actions>@include('admin.events.saveAnyway', ['refusal' => $refusal])</x-slot:actions>
        <x-slot:line>
            @if ($from !== null)
                Starting from {{ $from->title }}: what you leave empty is taken from it, all but its meetings.
            @elseif ($hold)
                A private use of an area. It books the area, and only admins see it.
            @else
                It is created as a draft, which nobody else sees until it is published.
            @endif
        </x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <input type="hidden" name="{{ CreateEvent::REPEAT_KEY }}" value="{{ $repeatKey }}">
        @if ($from !== null)
            <input type="hidden" name="fromEventId" value="{{ $from->id }}">
        @endif
        @if ($hold)
            <input type="hidden" name="hold" value="1">
        @endif
        @if (($values['waitlistMode'] ?? '') !== '')
            <input type="hidden" name="{{ EventInput::DRAWN }}[waitlistMode]" value="{{ $values['waitlistMode'] }}">
        @endif
        @include('admin.events.facts', [
            'form' => $form, 'values' => $values, 'courses' => $courses, 'categories' => $categories,
            'keptCourse' => null, 'keptCategories' => [], 'courseLeftLabel' => $from !== null ? 'As in the event it starts from' : null, 'courseFixed' => false, 'courseKnown' => $classCourse !== null,
            'class' => $from !== null && $from->course !== null ? $from : null, 'group' => null,
            'type' => $from !== null && $from->course !== null ? EventInput::CLASS_TYPE : '',
            'privateOffered' => true, 'fromLabel' => $fromLabel, 'currency' => $organization->organization()?->currency,
            'classCourse' => $classCourse, 'ownPrices' => $classCourse === null, 'taxChoices' => $taxChoices, 'classTaxClasses' => $classTaxClasses,
        ])
        @include('admin.events.place', ['form' => $form, 'values' => $values, 'areas' => $areas, 'keptArea' => null, 'leftLabel' => $from !== null ? 'As in the event it starts from' : 'Not yet'])
        @include('admin.events.doubleBooking', ['refusal' => $refusal])
        <fieldset class="mb-3" data-testid="dateAndTime">
            <legend class="form-label">Date and time</legend>
            @include('admin.shared.field', ['form' => $form, 'field' => 'meetings.0.startsAt', 'name' => 'meetings[0][startsAt]', 'label' => 'Starts', 'type' => 'datetime-local', 'hint' => 'Left empty, the event has no time yet.'])
            @include('admin.shared.field', ['form' => $form, 'field' => 'meetings.0.endsAt', 'name' => 'meetings[0][endsAt]', 'label' => 'Ends', 'type' => 'datetime-local', 'hint' => 'For a class, leave it empty to use the course\'s duration.'])
            @include('admin.events.repeatFields', ['form' => $form, 'start' => $typedStart, 'dayFrom' => 'meetings[0][startsAt]', 'onRepeat' => null, 'ofRun' => false])
        </fieldset>
        @if ($listingChoices !== null)
            @include('admin.events.listings.choices', ['form' => $form, 'courses' => $courses, 'leftGeneral' => $from !== null && $from->course === null, 'drawn' => false])
        @endif
        @if ($classCourse === null)
            <div class="mb-3" data-testid="eventPictureFields" data-mh-shown-when="{{ $pictureWhen }}">
                <x-photo-field id="event-picture" :name="EventPictureInput::FILE_FIELD" label="Picture" testid="eventPictureCamera" camera="environment" :picture="\App\Enums\PictureField::EventPicture"
                               :error="$faults->fieldFor($form, EventPictureInput::FILE_FIELD)" />
            </div>
        @endif
        @include('admin.events.classPicture', ['classCourses' => $classCourses])
    </x-modal-page>
</x-layouts.admin>
