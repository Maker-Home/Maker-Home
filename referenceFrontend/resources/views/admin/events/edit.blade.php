{{--
    The form that changes an event's facts (App\Http\Controllers\Admin\Events\ShowChangeEvent, W-39 step
    5): admin.events.facts, drawn with what the server holds now, and beside each field, under `drawn`,
    the value it was drawn with, so only what is typed otherwise is sent. $managed is the event as
    readManagedEvent answered it and $event its calendar part; $categories and $courses what the API gave,
    or a ShownRefusal each; $classCourse a class's course as readCourse answered it, or a ShownRefusal, or
    null for a general event; $classTaxClasses its course's tax classes drawn read only
    (App\Http\Controllers\Admin\Courses\CourseTaxClasses::forClass()), or null; $taxChoices the tax classes a general event's lines are offered
    (App\Http\Controllers\Admin\Events\EventTaxClasses::choices()), or null for a class, chosen as the
    event has them; $etag the event's version tag as this view read it (App\Support\Admin\RecordTags),
    which setting a class sends back. A class's form asks only what is its own, and draws its course's facts, its
    prices and its seats read only. A published event is not offered private, and keeps its course. Its
    times and location are the times form's: the form shows the location at its top, with Change the
    location, which opens that form (a move, for a published event) as a page of its own, since a modal
    opens no second one from inside it, while the event is not over. It is a
    form's own page (<x-modal-page>, sent as a file), opened in a modal from the event's page.

    After the fields, its picture (EVT-42): the picture it has, drawn small from the admin's own address,
    the kit's one picture field (<x-photo-field>, with public/assets/camera.js), and, where it has one, the
    tick Remove the picture. For a canceled event the field is drawn disabled with the reason, since its
    picture can be removed and no longer set. A refusal of the picture alone is drawn beside the field and
    not above the form; $othersSaved says the other changes were saved before the picture was refused,
    and the form is then drawn from the event as it now stands. The picture is a general event's alone: a
    class's description and picture are its course's, so a class's form draws in its place the course's
    picture and the line that says so (admin.events.classPicture), and a general event's form, where a
    course is chosen on it, shows the field while none is and each course's line while it is. Before it,
    where the event is posted (admin.events.listings.choices, $listingChoices), as its listings say.
--}}
@use('App\ApiClient\Course')
@use('App\ApiClient\EventState')
@use('App\Http\Controllers\Admin\Events\ChangeEvent')
@use('App\Http\Controllers\Admin\Events\EventInput')
@use('App\Http\Controllers\Admin\Events\EventPictureInput')
@use('App\Http\Controllers\Admin\Events\EventTaxClasses')
@use('App\Support\Admin\Events\EventWords')
@use('App\Support\Admin\MoneyAmount')
@inject('organization', 'App\Services\Admin\OrganizationTime')
@php
    $form = ChangeEvent::FORM;
    $categoryIds = array_map(static fn ($category): string => $category->id, $event->categories ?? []);
    sort($categoryIds);
    $typed = static fn ($money): string => $money === null ? '' : MoneyAmount::typed($money->amount, $money->currency);
    $values = [
        'title' => $event->title,
        'description' => $event->description ?? '',
        'categoryIds' => implode(' ', $categoryIds),
        'courseId' => $event->course?->id ?? EventInput::NO_COURSE,
        'private' => $managed->private ? '1' : '0',
        'registration' => $event->registration instanceof \BackedEnum ? $event->registration->value : (string) $event->registration,
        'guestLimit' => (string) ($event->guestLimit ?? 0),
        'waitlistMode' => $event->waitlistMode instanceof \BackedEnum ? $event->waitlistMode->value : (string) ($event->waitlistMode ?? ''),
        'waiverAsked' => $event->waiverAsked ? '1' : '0',
        'note' => $event->note ?? '',
    ];
    $isClass = $event->course !== null;
    if (! $isClass) {
        $values += [
            'seats' => $event->seats?->limit === null ? '' : (string) $event->seats->limit,
            'prices.member' => $typed($event->prices?->member),
            'prices.nonmember' => $typed($event->prices?->nonmember),
            'prices.materialsFee' => $typed($event->prices?->materialsFee),
            ...EventTaxClasses::values($managed->taxClasses),
        ];
    }
    $published = $managed->publishedAt !== null;
    $placeOpen = ! $event->over && $event->cancellation === null;
    $refusal = $faults->refusalFor($form);
    $canceled = $managed->state === EventState::Canceled;
    $pictureOnly = ! $canceled && EventPictureInput::isOfThePicture($refusal);
    $pictureWhen = null;
    $classCourses = [];
    if ($isClass) {
        $classCourses[] = $classCourse instanceof Course
            ? ['id' => $classCourse->id, 'name' => $classCourse->name, 'picture' => $classCourse->picture, 'when' => null]
            : ['id' => $event->course->id, 'name' => $event->course->name, 'picture' => null, 'when' => null];
    } elseif (! $published) {
        $pictureWhen = 'courseId:'.EventInput::NO_COURSE;
        foreach ($courses instanceof \App\Support\Api\ShownRefusal ? [] : $courses as $offered) {
            $classCourses[] = ['id' => $offered->id, 'name' => $offered->name, 'picture' => $offered->picture, 'when' => 'courseId:'.$offered->id];
        }
    }
@endphp
<x-layouts.admin title="Edit the event" width="reading">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/camera.js?v={{ (int) filemtime(public_path('assets/camera.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page title="Edit the event" id="changeEvent" testid="eventFactsForm" save="Save the changes" method="patch" files
                  :back="route('admin.events.show', ['eventId' => $event->id])"
                  :action="route('admin.events.change', ['eventId' => $event->id])"
                  :refusal="$pictureOnly ? null : $refusal" :etag="$etag">
        <x-slot:line>{{ $event->title }}</x-slot:line>
        @if ($othersSaved && $pictureOnly)
            <div class="alert alert-info" role="status" data-testid="othersSaved">{{ EventWords::OTHERS_SAVED }}</div>
        @endif
        <div class="mb-3" data-testid="eventLocation">
            <span class="form-label d-block">Location</span>
            <p class="mb-0"><span data-testid="eventLocationWords">{{ EventWords::place($event->place) }}</span>@if ($placeOpen) · <a href="{{ route('admin.events.meetings', ['eventId' => $event->id]) }}" data-mh-modal data-mh-page data-testid="changeLocation">Change the location</a>@endif</p>
        </div>
        @foreach ($values as $field => $value)
            <input type="hidden" name="{{ EventInput::DRAWN }}{{ collect(explode('.', $field))->map(fn (string $part): string => '['.$part.']')->implode('') }}" value="{{ $value }}">
        @endforeach
        @include('admin.events.facts', [
            'form' => $form, 'values' => $values, 'courses' => $courses, 'categories' => $categories,
            'keptCourse' => $event->course, 'keptCategories' => $event->categories ?? [], 'courseLeftLabel' => null, 'courseFixed' => $published, 'courseKnown' => false,
            'class' => $isClass ? $event : null, 'group' => $isClass ? null : $event->whoCanCome,
            'type' => $isClass ? EventInput::CLASS_TYPE : '',
            'privateOffered' => ! $published, 'fromLabel' => null, 'currency' => $organization->organization()?->currency,
            'classCourse' => $classCourse, 'ownPrices' => ! $isClass, 'taxChoices' => $taxChoices, 'classTaxClasses' => $classTaxClasses,
        ])
        @include('admin.events.listings.choices', ['form' => $form, 'courses' => $courses, 'leftGeneral' => false, 'drawn' => true])
        @if (! $isClass)
            <div class="mb-3" data-testid="eventPictureFields"@if ($pictureWhen !== null) data-mh-shown-when="{{ $pictureWhen }}"@endif>
                @if ($event->picture !== null)
                    <img class="mh-event-picture mh-event-picture--thumb mb-2" src="{{ route('admin.events.picture', ['eventId' => $event->id, 'eventPictureId' => $event->picture->id]) }}" width="{{ $event->picture->width }}" height="{{ $event->picture->height }}" alt="{{ $event->title }}" data-testid="eventPictureNow">
                @endif
                @if ($canceled)
                    <span class="form-label d-block">Picture</span>
                    <x-permitted-action :when="false" label="Choose a picture" testid="eventPictureField" :words="EventWords::CANCELED_PICTURE" />
                @else
                    <x-photo-field id="eventFacts-picture" :name="EventPictureInput::FILE_FIELD" label="Picture" testid="eventPictureCamera" camera="environment" :picture="\App\Enums\PictureField::EventPicture"
                                   :error="$faults->fieldFor($form, EventPictureInput::FILE_FIELD)" />
                @endif
                @if ($event->picture !== null)
                    <label class="form-check mt-3">
                        <input class="form-check-input" type="checkbox" name="{{ EventPictureInput::REMOVE_FIELD }}" value="1" data-testid="removePicture" @checked(old(EventPictureInput::REMOVE_FIELD) === '1')>
                        <span class="form-check-label">{{ EventWords::REMOVE_PICTURE }}</span>
                    </label>
                @endif
            </div>
        @endif
        @include('admin.events.classPicture', ['classCourses' => $classCourses])
    </x-modal-page>
</x-layouts.admin>
