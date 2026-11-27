{{--
    The form that changes an event's facts (App\Http\Controllers\Admin\Events\ShowChangeEvent, W-39 step
    5): admin.events.facts, drawn with what the server holds now, and beside each field, under `drawn`,
    the value it was drawn with, so only what is typed otherwise is sent. It is the event's one Edit. $event is the event as
    readEvent answered it; $categories and $courses what the API gave,
    or a ShownRefusal each; $classCourse a class's course as readCourse answered it, or a ShownRefusal, or
    null for a general event; $classTaxClasses its course's tax classes drawn read only
    (App\Http\Controllers\Admin\Courses\CourseTaxClasses::forClass()), or null; $taxChoices the tax classes a general event's lines are offered
    (App\Http\Controllers\Admin\Events\EventTaxClasses::choices()), or null for a class, chosen as the
    event has them; $etag the event's version tag as this view read it (App\Support\Admin\RecordTags),
    which the save sends back. A class's form asks only what is its own, and draws its course's facts, its
    prices and its seats read only. A general event's Store items (admin.store.listedFields, EVT-45): $itemRows
    the ticks, null for a class, whose items are its course's; $itemsListed what it lists as it was read; and
    $itemsWhyOff the kit's sentence where the person may not choose, else null. A published event is not offered private, and keeps its course. It is a
    form's own page (<x-modal-page>, sent as a file), opened in a modal from the event's page.

    After the facts, while $timesOpen says the event is not over, its times and location (EVT-15, EVT-8):
    Date and time (admin.events.dateAndTime), a row for each meeting with how it repeats under them, worded
    from the first row's start, and for an event of a run its rule, disabled; then Location
    (admin.events.place), offered from $areas and the area it holds already; and for a published event the
    Reason for a move, which people read on the calendar. The Reason is marked data-mh-shown-on-change
    (public/assets/formFits.js), so with script it is shown once a time or the place is changed, and with
    script off it is always shown; drawn again after a sending, it is shown. The group carries, under
    `drawn`, the place and each meeting's id as drawn, so Save sends the times only where they or the place
    changed, and the idempotency key ($idempotencyKey) its repeat is sent with. Each time is drawn and typed
    in the organization's zone, through App\Services\Admin\OrganizationTime, and each row carries the moment
    it was drawn with, so a time sent back as drawn keeps its moment where the clocks repeat an hour. A
    double booking is shown as a warning at the place, with Save anyway beside Save
    (admin.events.doubleBooking, admin.events.saveAnyway). Where $timesSaved says the times were saved
    before a later call was refused, or the new event's repeat was refused, the rows and the place are drawn
    as the event holds them, the rule as sent; $notices are what the form then says above it. The rows and
    the place are drawn as typed only where they were sent back with a refusal, and otherwise, after a
    refusal that kept nothing typed, from the event. The group is
    drawn disabled with the kit's sentence where $mayManage is false, and nothing of it is sent. An event
    that is over shows its location alone.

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
    is false, so nothing of it is sent. For an event of a run it follows the range chosen, as the other
    facts do, and is sent inside the facts' call.

    For a class, after Access, where $pay is given (App\Http\Controllers\Admin\InstructorPay\InstructorPayGroup),
    the group Instructor pay (admin.instructorPay.fields, INS-3), for a class whose attendance is submitted
    only where none was set then, to be set once: From the course first, then the fields,
    sent by its own call only where it changed, and drawn disabled with the kit's sentence for a person who
    may not set the pay. For an event of a run it is offered for This event alone.

    After them, where the read gives the event's links ($links, App\Http\Controllers\Admin\Events\EventLinksInput),
    the group Links (EVT-11): the rows the instructor's Links draws (events.linkRow, <x-repeater>), each
    with Edit, Remove, and Move up and Move down where there are two or more (public/assets/orderRows.js),
    and "+ Add link" under them, twenty at most, beside what the list was drawn with, so Save sends the list
    whole only where it changed. For an event of a run it follows the range chosen, as the facts do. It is
    drawn disabled with the kit's sentence ($linksWhyOff) where the event's answer says the person may not set
    them (`yours.maySetLinks`), so nothing of it is sent. A refusal of a link is drawn at its row, and one
    of the list under the rows.

    The event's own fields, its times and location, its listings and its picture are drawn disabled with the kit's sentence where
    $mayManage is false, so a person who may set the pay alone opens the form for that and sends nothing
    else.

    $othersSaved says a later call of the save was refused after an earlier one saved: the line it holds, that
    the other changes were saved or that some were and the rest is to be sent again, stands above the fields
    and the refusal at its field. The fields are drawn as typed where what was typed was not all saved, and
    otherwise from the event as it now stands (App\Support\Admin\SeveralCallSave). The values each field
    carries as drawn are the event's as it now stands, but where the form is drawn again from what was sent
    with its tag (App\Support\Admin\RecordTags::keptFromSending(), nothing saved): there the place and the
    meetings' ids go back as they were sent, as Access does, so a second press sends only what the person
    changed. A refusal that kept nothing typed of the form draws the fields from the event ($typedKept).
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
@use('App\Support\Admin\Events\EventWords')
@use('App\Support\Kit\NoPermission')
@use('App\ApiClient\RefusalCode')
@use('App\Support\Admin\Events\RepeatStart')
@inject('organization', 'App\Services\Admin\OrganizationTime')
@php
    $form = ChangeEvent::FORM;
    $categoryIds = array_map(static fn ($category): string => $category->id, $event->categories ?? []);
    sort($categoryIds);
    $values = [
        'title' => $event->title,
        'description' => $event->description ?? '',
        'categoryIds' => implode(' ', $categoryIds),
        'courseId' => $event->course?->id ?? EventInput::NO_COURSE,
        'private' => $event->private ? '1' : '0',
        'registration' => $event->registration instanceof \BackedEnum ? $event->registration->value : (string) $event->registration,
        'guestLimit' => (string) ($event->guestLimit ?? 0),
        'waitlistMode' => $event->waitlistMode instanceof \BackedEnum ? $event->waitlistMode->value : (string) ($event->waitlistMode ?? ''),
        'agreementsAsked' => $event->agreementsAsked ? '1' : '0',
        'note' => $event->note ?? '',
    ];
    $isClass = $event->course !== null;
    if (! $isClass) {
        $values += [
            // An event limited by its levels' numbers has no number of its own to draw (EVT-43).
            \App\Http\Controllers\Admin\Events\EventInput::CHANGE_HOURS => $event->pricingLevelChangeHoursBefore === null ? '' : (string) $event->pricingLevelChangeHoursBefore,
            \App\Support\Admin\Events\PricingLevelForm::KEEPS_FEE => $event->keepsMaterialsFee === true ? '1' : '0',
            'seats' => $event->seats?->limit === null || array_filter($event->pricingLevels ?? [], static fn (\App\ApiClient\PricingLevel $level): bool => ! $level->retired && $level->limit !== null) !== [] ? '' : (string) $event->seats->limit,
            \App\Support\Admin\Events\PricingLevelForm::FIELD => \App\Support\Admin\Events\PricingLevelForm::signatureOf($event->pricingLevels),
            ...EventTaxClasses::values($event->taxClasses, $event->pricingLevels),
        ];
    }
    $published = $event->publishedAt !== null;
    $refusal = $faults->refusalFor($form);
    $doubleBooked = $refusal?->knownCode() === RefusalCode::AreaClash;
    $canceled = $event->state === EventState::Canceled;
    $pictureOnly = ! $canceled && EventPictureInput::isOfThePicture($refusal);
    $typedKept = is_array(old(EventInput::DRAWN));
    $accessWhyOff = $mayChangeAccess ? null : NoPermission::WORDS;
    $ownWhyOff = $mayManage ? null : NoPermission::WORDS;
    $runRanges = $event->ranges !== null && $event->ranges->thisAndFollowing !== null ? $event->ranges : null;
    $sentRange = $refusal !== null ? old(EventInput::RANGE) : null;
    $otherRange = $runRanges !== null && in_array($sentRange, [EventRange::ThisAndFollowing->value, EventRange::AllEvents->value], true);
    $cells = ['id', 'startsAt', 'endsAt', 'shownStartsAt', 'shownEndsAt'];
    $timesTyped = $faults->form === $form && ! $timesSaved && is_array(old('meetings'));
    $rows = [];
    foreach ($timesTyped ? array_values(old('meetings')) : [] as $sent) {
        $sent = is_array($sent) ? $sent : [];
        $rows[] = array_map(static fn (string $cell): string => is_string($sent[$cell] ?? null) ? $sent[$cell] : '', array_combine($cells, $cells));
    }
    foreach ($timesTyped ? [] : $event->meetings as $meeting) {
        $rows[] = ['id' => $meeting->id, 'startsAt' => $organization->forField($meeting->startsAt), 'endsAt' => $organization->forField($meeting->endsAt), 'shownStartsAt' => $meeting->startsAt->format(\DateTimeInterface::ATOM), 'shownEndsAt' => $meeting->endsAt->format(\DateTimeInterface::ATOM)];
    }
    $place = $event->place;
    $placeValues = [
        'place.type' => $place === null ? '' : ($place->type instanceof \BackedEnum ? $place->type->value : $place->type),
        'place.areaId' => $place?->area?->id ?? '',
        'place.onlineLink' => $event->onlineLink ?? '',
        'place.words' => $place?->words ?? '',
    ];
    $ofRun = $event->firstOfRunId !== null || $event->runEndsOn !== null || $event->recurrence !== null || $runRanges !== null;
    $firstDay = $event->meetings === [] ? null : (\DateTimeImmutable::createFromFormat('!Y-m-d', $event->meetings[0]->day) ?: null);
    $typedFirst = $timesTyped && is_string(old('meetings.0.startsAt')) ? old('meetings.0.startsAt') : null;
    $start = $typedFirst !== null
        ? RepeatStart::typed($typedFirst, $organization->zone())
        : ($event->meetings === [] ? null : RepeatStart::of($event->meetings[0]->startsAt, $organization->zone()));
    $placeTyped = ! $timesSaved && is_array(old('place'));
    $timesFaults = $placeTyped ? $faults : new \App\Support\Admin\FormFaults();
    $sentDrawn = \App\Support\Admin\RecordTags::keptFromSending(request(), $form) ? old(EventInput::DRAWN) : null;
    $sentPlace = is_array($sentDrawn) && is_array($sentDrawn['place'] ?? null) ? $sentDrawn['place'] : null;
    $drawnPlace = $placeValues;
    $drawnMeetingIds = array_map(static fn ($meeting): string => $meeting->id, $event->meetings);
    if ($sentPlace !== null) {
        foreach (array_keys($placeValues) as $field) {
            $sentValue = $sentPlace[substr($field, strlen('place.'))] ?? null;
            $drawnPlace[$field] = is_string($sentValue) ? $sentValue : '';
        }
        $drawnMeetingIds = array_values(array_filter(is_array($sentDrawn[EventInput::MEETING_IDS] ?? null) ? $sentDrawn[EventInput::MEETING_IDS] : [], is_string(...)));
    }
    $isMove = $event->state === EventState::Published;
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
        <script src="/assets/orderRows.js?v={{ (int) filemtime(public_path('assets/orderRows.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page title="Edit the event" id="changeEvent" testid="eventFactsForm" save="Save" method="patch" files
                  :back="route('admin.events.show', ['eventId' => $event->id])"
                  :action="route('admin.events.change', ['eventId' => $event->id])"
                  :refusal="$pictureOnly || $doubleBooked ? null : $refusal" :etag="$etag"
                  :saveShownWhen="$runRanges !== null ? 'range:'.EventRange::ThisEvent->value : null">
        <x-slot:actions>
            @if ($runRanges !== null)
                @foreach ([EventRange::ThisAndFollowing->value => $runRanges->thisAndFollowing, EventRange::AllEvents->value => $runRanges->allEvents] as $range => $rangeCount)
                    @if ($rangeCount !== null && $rangeCount->events > 0)
                        <x-button variant="primary" :name="EventInput::RANGE" :value="$range" :testid="'saveRange-'.($range)" data-mh-shown-when="range:{{ $range }}">Save {{ $rangeCount->events === 1 ? '1 event' : $rangeCount->events.' events' }}</x-button>
                    @endif
                @endforeach
            @endif
            @include('admin.events.saveAnyway', ['refusal' => $refusal])
        </x-slot:actions>
        <x-slot:line>{{ $event->title }}</x-slot:line>
        @if ($runRanges !== null)
            @include('admin.events.rangeChoice', ['form' => $form, 'ranges' => $runRanges, 'nothingLeft' => 'Nothing left to change', 'thisEventOpen' => ! $canceled])
        @endif
        @if ($othersSaved)
            <div class="alert alert-info" role="status" data-testid="othersSaved">{{ $othersSaved }}</div>
        @endif
        @foreach ($notices as $notice)
            <div class="alert alert-warning" role="alert" data-testid="savedNotice">{{ $notice }}</div>
        @endforeach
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
            'levels' => $isClass ? null : $event->pricingLevels,
        ])
        @if ($itemRows !== null)
            @include('admin.store.listedFields', ['rows' => $itemRows, 'listed' => $itemsListed, 'form' => $form, 'whyOff' => $itemsWhyOff])
        @endif
        </fieldset>
        @if ($timesOpen)
            <fieldset @disabled($ownWhyOff !== null) data-testid="eventTimes">
                <input type="hidden" name="{{ \App\Support\Admin\IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
                @foreach ($drawnPlace as $field => $value)
                    <input type="hidden" name="{{ EventInput::DRAWN }}{{ collect(explode('.', $field))->map(fn (string $part): string => '['.$part.']')->implode('') }}" value="{{ $value }}">
                @endforeach
                @foreach ($drawnMeetingIds as $meetingId)
                    <input type="hidden" name="{{ EventInput::DRAWN }}[{{ EventInput::MEETING_IDS }}][]" value="{{ $meetingId }}">
                @endforeach
                @include('admin.events.dateAndTime', ['form' => $form, 'rows' => $rows, 'start' => $start, 'ofRun' => $ofRun, 'rule' => $event->recurrence, 'ruleDay' => $firstDay])
                <div data-testid="eventPlace">
                    @include('admin.events.place', ['form' => $form, 'values' => $placeValues, 'areas' => $areas, 'keptArea' => $place?->area, 'leftLabel' => null, 'placeTyped' => $placeTyped])
                    @include('admin.events.doubleBooking', ['refusal' => $refusal])
                    @if ($isMove)
                        <div data-testid="moveReason"@if ($faults->form !== $form) data-mh-shown-on-change="meetings place"@endif>
                            <x-field :form="$form" :faults="$timesFaults" field="reason" label="Reason" type="textarea" hint="Asked where a time or the location changes. People read it on the calendar, beside the event." />
                        </div>
                    @endif
                </div>
                @if ($ownWhyOff !== null)
                    <div class="form-hint mb-3" data-testid="eventTimesNoPermission">{{ $ownWhyOff }}</div>
                @endif
            </fieldset>
        @else
            <div class="mb-3" data-testid="eventLocation">
                <span class="form-label d-block">Location</span>
                <p class="mb-0" data-testid="eventLocationWords">{{ EventWords::place($event->place) }}</p>
            </div>
        @endif
        @if ($accessChoices !== null)
            <div data-mh-shown-when="registration:{{ EventRegistration::Here->value }}" data-testid="eventEditAccess">
                <fieldset @disabled($accessWhyOff !== null) data-testid="eventAccessGroup">
                    @include('admin.shared.eventAccessFields', ['accessForm' => $form, 'accessPrefix' => \App\Support\Admin\Events\EventAccessFields::GROUP.'.', 'access' => $event->access, 'accessChoices' => $accessChoices, 'accessDrawn' => true, 'accessNote' => null])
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
        @if ($links !== null)
            <fieldset class="mb-3" @disabled($linksWhyOff !== null) data-testid="eventLinksGroup">
                <legend class="form-label">Links</legend>
                <p class="form-hint mt-0">Slides, a video or a page to read, in this order. Only the people registered see them.</p>
                <input type="hidden" name="{{ \App\Http\Controllers\Admin\Events\EventLinksInput::DRAWN }}" value="{{ $links['drawn'] }}">
                <x-repeater :name="\App\Support\Events\EventLinkRows::FIELD" thing="link" :rows="$links['rows']" :blank="['title' => '', 'address' => '', 'position' => '']" row="events.linkRow"
                            :with="['form' => $form, 'faults' => $faults]" testid="eventLinkRow" :most="\App\Support\Events\EventLinkRows::MOST" :most-words="\App\Http\Controllers\Admin\Events\EventLinksInput::MOST_WORDS" ordered
                            :disabled="$linksWhyOff === null ? null : 'eventLinksNoPermission'" />
                @if ($faults->fieldFor($form, \App\Support\Events\EventLinkRows::FIELD) !== null)
                    <div class="invalid-feedback d-block" data-testid="eventLinksFault">{{ $faults->fieldFor($form, \App\Support\Events\EventLinkRows::FIELD) }}</div>
                @endif
                @if ($linksWhyOff !== null)
                    <div class="form-hint mb-3" id="eventLinksNoPermission" data-testid="eventLinksNoPermission">{{ $linksWhyOff }}</div>
                @endif
            </fieldset>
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
                    <x-permitted-action operation="setEventPicture" :when="false" label="Choose a picture" testid="eventPictureField" :words="EventWords::CANCELED_PICTURE" />
                @else
                    <x-photo-field id="eventFacts-picture" :name="EventPictureInput::FILE_FIELD" label="Picture" testid="eventPictureCamera" camera="environment" :picture="\App\Enums\PictureField::EventPicture"
                                   :error="$faults->fieldFor($form, EventPictureInput::FILE_FIELD)" />
                @endif
                @if ($event->picture !== null)
                    <div class="mt-3">
                        <x-field field="removePicture" :name="EventPictureInput::REMOVE_FIELD" id="eventFacts-removePicture" :label="EventWords::REMOVE_PICTURE" type="checkbox" value="1" :checked="old(EventPictureInput::REMOVE_FIELD) === '1'" testid="removePicture" />
                    </div>
                @endif
            </div>
        @endif
        @include('admin.events.classPicture', ['classCourses' => $classCourses])
        </fieldset>
    </x-modal-page>
</x-layouts.admin>
