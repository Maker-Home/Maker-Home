{{--
    The form that changes an event's facts (App\Http\Controllers\Admin\Events\ShowChangeEvent, W-39 step
    5): admin.events.facts, drawn with what the server holds now, and beside each field, under `drawn`,
    the value it was drawn with, so only what is typed otherwise is sent. $event is the event as
    readEvent answered it; $categories and $courses what the API gave,
    or a ShownRefusal each; $classCourse a class's course as readCourse answered it, or a ShownRefusal, or
    null for a general event; $classTaxClasses its course's tax classes drawn read only
    (App\Http\Controllers\Admin\Courses\CourseTaxClasses::forClass()), or null; $taxChoices the tax classes a general event's lines are offered
    (App\Http\Controllers\Admin\Events\EventTaxClasses::choices()), or null for a class, chosen as the
    event has them; $etag the event's version tag as this view read it (App\Support\Admin\RecordTags),
    which the save sends back. A class's form asks only what is its own, and draws its course's facts, its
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

    For an event of a run, the form first asks which events take the changes (admin/events/rangeChoice.blade.php,
    EVT-15): This event, This and following events or All events. The button alone carries the count the
    read answered ($event->ranges), "Save" or "Save 4 events", and follows the choice by
    data-mh-shown-when; a button of a range sends that range itself. This event is offered and chosen on an
    event that is over too, since an edit acts on it, and on none that is canceled. Post to is drawn
    disabled while another choice than This event is chosen.

    After the prices and seats, while people register here (data-mh-shown-when), what a registration lets
    its holder into (EVT-34, EVT-39): the one partial admin/shared/eventAccessFields.blade.php, as the
    course form draws it, carrying the signature of what it drew so that only a change is sent, offered from
    $accessChoices (App\Http\Controllers\Admin\Events\EventAccessChoices), and left out where the read
    gave no access ($accessChoices null). It is drawn disabled with the kit's sentence where $mayChangeAccess
    is false, so nothing of it is sent. For an event of a run it is drawn only while This event is chosen,
    and in its place, while another choice is, Access is drawn disabled with what to choose, since the range
    does not reach access. With script off both are drawn, so the group is drawn disabled where the range
    chosen when the page is drawn is another than This event.

    For a class, after Access, where $pay is given (App\Http\Controllers\Admin\InstructorPay\InstructorPayGroup),
    the group Instructor pay (admin.instructorPay.fields, INS-3), for a class whose attendance is submitted
    only where none was set then, to be set once: From the course first, then the fields,
    sent by its own call only where it changed, and drawn disabled with the kit's sentence for a person who
    may not set the pay. For an event of a run it is offered for This event alone, as Access is.

    The event's own fields, its listings and its picture are drawn disabled with the kit's sentence where
    $mayManage is false, so a person who may set the pay alone opens the form for that and sends nothing
    else.

    $othersSaved says a later call of the save was refused after an earlier one saved: the line that the
    other changes were saved stands above the fields and the refusal at its field. The fields are drawn as
    typed where what was typed was not all saved, and otherwise from the event as it now stands
    (App\Support\Admin\SeveralCallSave). The values each field carries as drawn are always the event's as
    it now stands. A refusal that kept nothing typed draws the fields from the event ($typedKept).
--}}
@use('App\ApiClient\Course')
@use('App\ApiClient\EventRange')
@use('App\ApiClient\EventRegistration')
@use('App\ApiClient\EventState')
@use('App\Http\Controllers\Admin\Events\ChangeEvent')
@use('App\Http\Controllers\Admin\Events\EventInput')
@use('App\Http\Controllers\Admin\Events\EventPictureInput')
@use('App\Http\Controllers\Admin\Events\EventTaxClasses')
@use('App\Http\Controllers\Admin\InstructorPay\PayArrangementWords')
@use('App\Support\Admin\EventAccessWords')
@use('App\Support\Admin\Events\EventWords')
@use('App\Support\Admin\SeveralCallSave')
@use('App\Support\Kit\NoPermission')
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
        'private' => $event->private ? '1' : '0',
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
            ...EventTaxClasses::values($event->taxClasses),
        ];
    }
    $published = $event->publishedAt !== null;
    $placeOpen = ! $event->over && $event->cancellation === null;
    $refusal = $faults->refusalFor($form);
    $canceled = $event->state === EventState::Canceled;
    $pictureOnly = ! $canceled && EventPictureInput::isOfThePicture($refusal);
    $typedKept = is_array(old()) && old() !== [];
    $accessWhyOff = $mayChangeAccess ? null : NoPermission::WORDS;
    $ownWhyOff = $mayManage ? null : NoPermission::WORDS;
    $runRanges = $event->ranges !== null && $event->ranges->thisAndFollowing !== null ? $event->ranges : null;
    $sentRange = $refusal !== null ? old(EventInput::RANGE) : null;
    $otherRange = $runRanges !== null && in_array($sentRange, [EventRange::ThisAndFollowing->value, EventRange::AllEvents->value], true);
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
    <x-modal-page title="Edit the event" id="changeEvent" testid="eventFactsForm" :save="$runRanges !== null ? 'Save' : 'Save the changes'" method="patch" files
                  :back="route('admin.events.show', ['eventId' => $event->id])"
                  :action="route('admin.events.change', ['eventId' => $event->id])"
                  :refusal="$pictureOnly ? null : $refusal" :etag="$etag"
                  :saveShownWhen="$runRanges !== null ? 'range:'.EventRange::ThisEvent->value : null">
        @if ($runRanges !== null)
            <x-slot:actions>
                @foreach ([EventRange::ThisAndFollowing->value => $runRanges->thisAndFollowing, EventRange::AllEvents->value => $runRanges->allEvents] as $range => $rangeCount)
                    @if ($rangeCount !== null && $rangeCount->events > 0)
                        <button type="submit" class="btn btn-primary" name="{{ EventInput::RANGE }}" value="{{ $range }}" data-mh-shown-when="range:{{ $range }}" data-testid="saveRange-{{ $range }}">Save {{ $rangeCount->events === 1 ? '1 event' : $rangeCount->events.' events' }}</button>
                    @endif
                @endforeach
            </x-slot:actions>
        @endif
        <x-slot:line>{{ $event->title }}</x-slot:line>
        @if ($runRanges !== null)
            @include('admin.events.rangeChoice', ['form' => $form, 'ranges' => $runRanges, 'nothingLeft' => 'Nothing left to change', 'thisEventOpen' => ! $canceled])
        @endif
        @if ($othersSaved)
            <div class="alert alert-info" role="status" data-testid="othersSaved">{{ SeveralCallSave::OTHERS_SAVED }}</div>
        @endif
        <div class="mb-3" data-testid="eventLocation">
            <span class="form-label d-block">Location</span>
            <p class="mb-0"><span data-testid="eventLocationWords">{{ EventWords::place($event->place) }}</span>@if ($placeOpen) · <a href="{{ route('admin.events.meetings', ['eventId' => $event->id]) }}" data-mh-modal data-mh-page data-testid="changeLocation">Change the location</a>@endif</p>
        </div>
        @foreach ($values as $field => $value)
            <input type="hidden" name="{{ EventInput::DRAWN }}{{ collect(explode('.', $field))->map(fn (string $part): string => '['.$part.']')->implode('') }}" value="{{ $value }}">
        @endforeach
        @if ($ownWhyOff !== null)
            <div class="form-hint mb-3" data-testid="eventNoPermission">{{ $ownWhyOff }}</div>
        @endif
        <fieldset @disabled($ownWhyOff !== null) data-testid="eventOwnFields">
        @include('admin.events.facts', [
            'form' => $form, 'values' => $values, 'courses' => $courses, 'categories' => $categories,
            'keptCourse' => $event->course, 'keptCategories' => $event->categories ?? [], 'courseLeftLabel' => null, 'courseFixed' => $published, 'courseKnown' => false,
            'class' => $isClass ? $event : null, 'group' => $isClass ? null : $event->whoCanCome,
            'type' => $isClass ? EventInput::CLASS_TYPE : '',
            'privateOffered' => ! $published, 'fromLabel' => null, 'currency' => $organization->organization()?->currency,
            'classCourse' => $classCourse, 'ownPrices' => ! $isClass, 'taxChoices' => $taxChoices, 'classTaxClasses' => $classTaxClasses, 'typedKept' => $typedKept,
        ])
        </fieldset>
        @if ($accessChoices !== null)
            <div data-mh-shown-when="registration:{{ EventRegistration::Here->value }}" data-testid="eventEditAccess">
                @if ($runRanges !== null)
                    <fieldset class="mb-3" disabled data-mh-shown-when="range:{{ EventRange::ThisAndFollowing->value }} {{ EventRange::AllEvents->value }}" data-testid="eventAccessForRange">
                        <legend class="form-label">Access</legend>
                        <p class="form-hint mt-0 mb-0">{{ EventAccessWords::THIS_EVENT_ONLY }}</p>
                    </fieldset>
                @endif
                <fieldset @disabled($accessWhyOff !== null || $otherRange) @if ($runRanges !== null) data-mh-shown-when="range:{{ EventRange::ThisEvent->value }}"@endif data-testid="eventAccessGroup">
                    @include('admin.shared.eventAccessFields', ['accessForm' => $form, 'accessPrefix' => '', 'access' => $event->access, 'accessChoices' => $accessChoices, 'accessDrawn' => true, 'accessNote' => null])
                    @if ($accessWhyOff !== null)
                        <div class="form-hint mb-3" data-testid="eventAccessNoPermission">{{ $accessWhyOff }}</div>
                    @endif
                </fieldset>
            </div>
        @endif
        @if ($pay !== null)
            <div data-testid="eventEditPay">
                @if ($runRanges !== null)
                    <fieldset class="mb-3" disabled data-mh-shown-when="range:{{ EventRange::ThisAndFollowing->value }} {{ EventRange::AllEvents->value }}" data-testid="instructorPayForRange">
                        <legend class="form-label">Instructor pay</legend>
                        <p class="form-hint mt-0 mb-0">{{ PayArrangementWords::THIS_EVENT_ONLY }}</p>
                    </fieldset>
                @endif
                @include('admin.instructorPay.fields', ['form' => $form, 'pay' => $pay, 'off' => $otherRange, 'shownWhen' => $runRanges !== null ? 'range:'.EventRange::ThisEvent->value : null])
            </div>
        @endif
        <fieldset @disabled($ownWhyOff !== null) data-testid="eventOwnFieldsAfter">
        @include('admin.events.listings.choices', ['form' => $form, 'courses' => $courses, 'leftGeneral' => false, 'drawn' => true, 'typedKept' => $typedKept,
            'rangeShownWhen' => $runRanges === null ? null : ['on' => 'range:'.EventRange::ThisEvent->value, 'off' => 'range:'.EventRange::ThisAndFollowing->value.' '.EventRange::AllEvents->value]])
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
        </fieldset>
    </x-modal-page>
</x-layouts.admin>
