{{--
    One event's page, which is its form (App\Http\Controllers\Admin\Events\ShowEvent, ADM-1, W-39, W-54, EVT-8,
    EVT-15, D317), for a class and for a general event, under its head (<x-record-head>, the part #eventHead,
    marked `renews`), which stays in view: the way back and stepping ($steps), the title, in its line the
    event's status in its tone, "Private" where it is and its type; Save, which sends the form, and for an
    event of a run one Save for each choice of Which events, each carrying the count the read answered
    ($event->ranges), "Save 4 events", and shown while its choice is chosen; Discard and "Unsaved changes"; and
    More. Save is drawn disabled with $saveWhyOff where no group is open to the person, or the event is
    canceled. More holds, as $actions offers them for the event's state (App\Support\Admin\Events\EventActions),
    each drawn disabled where the person may not make its call: Publish behind its box, which says who will
    see it and that it is never taken back; Duplicate, a link to the page that makes an event from this one;
    and, under a divider, Cancel the event, with its reason, and for an event of a run which events
    (admin/events/rangeChoice.blade.php) with the button of each and how many will be told and refunded.
    $publishKey and $cancelKey are the boxes' idempotency keys; each carries the event's tag. A refusal of
    Publish, and of Cancel where Cancel is no longer offered, is the page's notice; one of Cancel is drawn in
    its box, which opens again with it.

    Under the head, in a part of its own that holds no field (#eventNotices): Canceled, with its reason and
    its moment; Moved after it was published; the line that leads to an instructor's request that waits;
    "Its last meeting has ended."; and the notices that a new event's picture or tax classes were not saved.

    The part #eventDetails holds the form (#eventForm, PATCH to admin.events.change, sent as a file for the
    picture, acting in place and redrawing ShowEvent::SAVED), with the token, $etag, the idempotency key the
    repeat is sent with, the form's refusal (after a Save over an event changed since, with the way to it as
    it stands and that what was typed is kept, <x-changed-since>), the line of what was saved ($othersSaved),
    $notices, and for an event of a run Which events, all standing before its first section. Its sections:
    - Details: What it is, the course (a choice on a draft, words on a published event) and its line, a
      class's facts from its course or a general event's title, text and categories, a private use of an
      area on an event not published, and a note for this one (admin.events.facts); beside it the card
      Picture (a general event's field, or a class's course's picture, admin.events.classPicture) and About:
      the type, Created and Published.
    - Date and place (admin.events.dateAndPlace): Date and time, with Repeat and the line of a run; beside it
      Location, with a double booking's words and Book anyway, and on a published event Reason.
    - Who can attend (admin.events.whoCanAttend); beside it What it asks, in the server's words.
    - Registration and prices (admin.events.registrationAndPrices), its group Registration and cancellation
      among it, a new class's starting from its course's terms; beside it the seats as text, a part of
      their own (#eventSeats), the guests each person may bring and when a seat frees, and a general event's
      Store items.
    - Access (admin.events.access), where the read gives it.
    - Instructor pay, for a class: the group's fields (admin.events.instructorPay), or where the group is
      not drawn the arrangement as words (admin.instructorPay.card).
    - Links and posting: a class's course's documents, read only, over the event's own links; beside it Post
      to (admin.events.listings.choices) and where it is posted (admin.events.listings.card, #eventListings,
      which holds no field).
    Each group is drawn disabled with the kit's sentence where $open says it is not open to the person, and
    is then not sent. A canceled event draws every group disabled, each by its own fieldset, so what is no
    field of the form (where it is posted, with Copy beside what to post) stays usable.

    After the form, in the part #eventPeople: on a canceled general event the section Picture, with Remove
    the picture behind its box and Set a picture drawn disabled with why; and the section People: who teaches
    it (admin/events/instructors.blade.php, whose Add and Remove redraw the form too where
    $instructorsRedrawForm says it draws Instructor pay), who is registered,
    who came in on its passes ($accessLog), who is waiting, the seats held and the check-in tablets. Each of
    their presses, and each form a press opens, keeps the list's address the page was opened from, so a head
    it draws again still steps.

    Beside the sections, the At a glance column (admin.events.glance): the status with the first meeting's
    day and times, the Summary, and what it opens where it opens doors or tools.

    With $event null it is the page that makes an event (App\Http\Controllers\Admin\Events\ShowNewEvent):
    New event, Duplicate ($from, the event it starts from), Book an area ($hold) or Schedule a class ($course),
    under the same head with Back alone ($steps) to where it was opened from, its button, Create or Book the
    area, which can be pressed from the start, drawn disabled with $saveWhyOff where the person may not make an
    event, and neither More nor Discard. A line under the head says what the page makes. Its form
    (#eventForm, POST to admin.events.create, sent as a page and as a file for the picture) carries its
    idempotency key and the repeat's ($repeatKey), and the same sections from the same field views: Details
    with the picture, Date and place (the first meeting with Repeat under it, and the place with a double
    booking's words and Book anyway), Who can attend, Registration and prices with a general event's Store
    items ($itemRows, $itemsListed, $itemsWhyOff), Access from what it starts with ($newAccess), Links and
    posting, the links typed ($links, $linksWhyOff) and Post to, which Book an area does not draw, and People
    with Instructors alone, a line of pills searched from the roll (admin.picks.people), or a class's among
    its course's instructors (admin.picks.courseInstructors, the course $instructorsCourse, or for a course
    chosen in Details a line for each course offered, shown and sent while it is chosen, with Show the
    course's instructors to draw the page again for it with script off), and drawn without
    its add control and the kit's sentence where $instructorsWhyOff says so. Instructor pay, Which events,
    the notices and the other cards of People are not drawn: they are of an event that exists.
--}}
@use('App\ApiClient\Course')
@use('App\ApiClient\EventRange')
@use('App\ApiClient\EventState')
@use('App\ApiClient\RefusalCode')
@use('App\Http\Controllers\Admin\Events\ChangeEvent')
@use('App\Http\Controllers\Admin\Events\CreateEvent')
@use('App\Http\Controllers\Admin\Events\EventInput')
@use('App\Http\Controllers\Admin\Events\EventPictureInput')
@use('App\Http\Controllers\Admin\Events\EventTaxClasses')
@use('App\Http\Controllers\Admin\Events\RemoveEventPicture')
@use('App\Http\Controllers\Admin\Events\ShowEvent')
@use('App\Support\Admin\Events\EventDetailsDrawn')
@use('App\Support\Admin\Events\EventWords')
@use('App\Support\Admin\Events\TermsForm')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\RecordTags')
@use('App\Support\Api\ShownRefusal')
@use('App\Support\Events\ChangeRequestWords')
@use('App\Support\Kit\NoPermission')
@inject('organization', 'App\Services\Admin\OrganizationTime')
@php
    $new = $event === null;
    $form = $new ? CreateEvent::FORM : ChangeEvent::FORM;
    $refusal = $faults->refusalFor($form);
    $doubleBooked = $refusal?->knownCode() === RefusalCode::AreaClash;
    $currency = $organization->organization()?->currency;
    $saves = [];
    if ($new) {
        // A new event's page: New event, Duplicate ($from), Book an area ($hold) or Schedule a class ($course).
        $here = null;
        $runRanges = null;
        $canceled = false;
        $published = false;
        $isClass = $classCourse !== null;
        $fromClass = $from !== null && $from->course !== null ? $from : null;
        $title = $from !== null ? 'Duplicate the event' : ($hold ? 'Book an area' : 'New event');
        $values = $from !== null ? EventTaxClasses::values($from->course === null && ($taxChoices['mayTax'] ?? false) ? $from->taxClasses : null) : [
            'courseId' => $course ?? EventInput::NO_COURSE,
            'private' => $hold ? '1' : '0',
            'registration' => $hold ? \App\ApiClient\EventRegistration::None->value : \App\ApiClient\EventRegistration::Here->value,
            'agreementsAsked' => '1',
            'place.type' => $hold ? \App\ApiClient\EventPlaceType::Area->value : '',
            'waitlistMode' => $organization->organization()?->waitlistMode->value ?? '',
        ];
        // A duplicate of an event in areas is in areas, its first meeting naming the areas the first meeting it
        // starts from names, each for the whole meeting (EVT-25), since a meeting's areas are sent with it.
        $firstAreas = [];
        if ($from !== null && $from->place?->type === \App\ApiClient\EventPlaceType::Area) {
            $values['place.type'] = \App\ApiClient\EventPlaceType::Area->value;
            foreach (($from->meetings[0] ?? null)?->areas ?? [] as $fromArea) {
                $firstAreas[] = ['areaId' => $fromArea->area->id, 'startsAt' => '', 'endsAt' => '', 'shownStartsAt' => '', 'shownEndsAt' => ''];
            }
        }
        $fromLabel = $from !== null ? 'Left unchosen, it is as in the event it starts from.' : null;
        $courseLeftLabel = $from !== null ? 'As in the event it starts from' : null;
        $type = $fromClass !== null ? EventInput::CLASS_TYPE : '';
        $typedKept = true;
        $pictureOnly = EventPictureInput::isOfThePicture($refusal);
        $typedStart = $faults->form === $form && is_string(old('meetings.0.startsAt')) ? \App\Support\Admin\Events\RepeatStart::typed(old('meetings.0.startsAt'), $organization->zone()) : null;
        $ownWhyOff = $saveWhyOff;
        $pictureWhen = null;
        $classCourses = [];
        if ($classCourse instanceof Course) {
            $classCourses[] = ['id' => $classCourse->id, 'name' => $classCourse->name, 'picture' => $classCourse->picture, 'when' => null];
        } elseif ($classCourse !== null) {
            $classCourses[] = ['id' => (string) ($from?->course->id ?? $course), 'name' => $from?->course->name ?? '', 'picture' => null, 'when' => null];
        } else {
            $pictureWhen = 'courseId:'.($from !== null ? ' ' : '').EventInput::NO_COURSE;
            foreach ($courses instanceof ShownRefusal ? [] : $courses as $offered) {
                $classCourses[] = ['id' => $offered->id, 'name' => $offered->name, 'picture' => $offered->picture, 'when' => 'courseId:'.$offered->id];
            }
        }
        $offeredCourseIds = array_map(static fn ($offered): string => $offered->id, $courses instanceof ShownRefusal ? [] : $courses);
        $choice = EventDetailsDrawn::courseChoice($fromClass, $classCourse, null, false, $classCourse !== null, $courseLeftLabel, $type, $offeredCourseIds);
        $courseFacts = $fromClass ?? ($classCourse instanceof Course ? $classCourse : null);
        $courseFactsId = $fromClass?->course?->id ?? ($classCourse instanceof Course ? $classCourse->id : null);
        $factsArguments = [
            'keptCourse' => null, 'keptCategories' => [], 'courseLeftLabel' => $courseLeftLabel, 'courseFixed' => false, 'courseKnown' => $classCourse !== null,
            'class' => $fromClass, 'type' => $type, 'privateOffered' => true, 'fromLabel' => $fromLabel,
        ];
        $ownPrices = $classCourse === null;
        // A new class starts with its course's terms, each null for the organization's setting (EVT-1, EVT-7).
        $termsDrawn = $classCourse instanceof Course && $from === null
            ? ['closes' => $classCourse->registrationClosesHoursBefore, 'cancel' => $classCourse->cancelHoursBefore, 'refund' => $classCourse->cancellationFeePercent, 'classLine' => 'Starts as the course\'s; this class keeps its own.']
            : ['closes' => null, 'cancel' => null, 'refund' => null];
        $levels = null;
        $payShown = false;
        $pictureApart = false;
        $sections = array_filter([
            'eventDetailsSection' => 'Details',
            'eventDateSection' => 'Date and place',
            'eventAttendSection' => 'Who can attend',
            'eventRegistrationSection' => 'Registration and prices',
            'eventAccessSection' => $accessChoices !== null ? 'Access' : null,
            'eventLinksSection' => 'Links and posting',
            'eventPeopleSection' => 'People',
        ], is_string(...));
        $linksOff = $linksWhyOff;
        $accessNow = $newAccess;
    } else {
        $from = null;
        $hold = false;
        $course = null;
        $title = $event->title;
        $here = route('admin.events.show', ['eventId' => $event->id, ...$fromList]);
        $runRanges = $event->ranges !== null && $event->ranges->thisAndFollowing !== null ? $event->ranges : null;
        $canceled = $event->state === EventState::Canceled;
        $isClass = $event->course !== null;
        $published = $event->publishedAt !== null;
        $publishRefusal = $faults->refusalFor(ShowEvent::PUBLISH_FORM);
        $cancelRefusal = $faults->refusalFor(ShowEvent::CANCEL_FORM);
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
        // The terms the event states, each left out of its read where it follows the organization's setting (EVT-7),
        // so the switch Use the organization's settings starts on where it states none.
        $termsDrawn = ['closes' => $event->registrationClosesHoursBefore, 'cancel' => $event->cancelHoursBefore, 'refund' => $event->cancellationFeePercent];
        $values += TermsForm::drawn($termsDrawn['closes'], $termsDrawn['cancel'], $termsDrawn['refund']);
        if (! $isClass) {
            $values += [
                // An event limited by its levels' numbers has no number of its own to draw (EVT-43).
                TermsForm::CHANGE => $event->pricingLevelChangeHoursBefore === null ? '' : (string) $event->pricingLevelChangeHoursBefore,
                \App\Support\Admin\Events\PricingLevelForm::KEEPS_FEE => $event->keepsMaterialsFee === true ? '1' : '0',
                'seats' => $event->seats?->limit === null || array_filter($event->pricingLevels ?? [], static fn (\App\ApiClient\PricingLevel $level): bool => ! $level->retired && $level->limit !== null) !== [] ? '' : (string) $event->seats->limit,
                \App\Support\Admin\Events\PricingLevelForm::FIELD => \App\Support\Admin\Events\PricingLevelForm::signatureOf($event->pricingLevels),
                ...EventTaxClasses::values($event->taxClasses, $event->pricingLevels),
            ];
        }
        $pictureOnly = ! $canceled && EventPictureInput::isOfThePicture($refusal);
        $typedKept = is_array(old(EventInput::DRAWN));
        $fromLabel = null;
        // A canceled event's whole form is drawn disabled, and no group then says it is not the person's.
        $whyOff = static fn (bool $isOpen): ?string => $isOpen || $canceled ? null : NoPermission::WORDS;
        $ownWhyOff = $whyOff($open['own']);
        $itemsWhyOff = $whyOff($open['items']);
        $linksOff = $whyOff($open['links']);
        $accessNow = $event->access;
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
            foreach ($courses instanceof ShownRefusal ? [] : $courses as $offered) {
                $classCourses[] = ['id' => $offered->id, 'name' => $offered->name, 'picture' => $offered->picture, 'when' => 'courseId:'.$offered->id];
            }
        }
        $offeredCourseIds = array_map(static fn ($offered): string => $offered->id, $courses instanceof ShownRefusal ? [] : $courses);
        if ($event->course !== null && ! in_array($event->course->id, $offeredCourseIds, true)) {
            $offeredCourseIds[] = $event->course->id;
        }
        $choice = EventDetailsDrawn::courseChoice($isClass ? $event : null, $classCourse, $event->course, $published, false, null, $isClass ? EventInput::CLASS_TYPE : '', $offeredCourseIds);
        $courseFacts = $isClass ? $event : null;
        $courseFactsId = $event->course?->id;
        $factsArguments = [
            'keptCourse' => $event->course, 'keptCategories' => $event->categories ?? [], 'courseLeftLabel' => null, 'courseFixed' => $published, 'courseKnown' => false,
            'class' => $isClass ? $event : null,
            'type' => $isClass ? EventInput::CLASS_TYPE : '', 'privateOffered' => ! $published, 'fromLabel' => null,
        ];
        $ownPrices = ! $isClass;
        // A class's levels are drawn from its course; its own read is given for which of them are sold out.
        $levels = $event->pricingLevels;
        $payShown = $isClass && ($pay !== null || $payCard !== null);
        $pictureApart = $canceled && ! $isClass;
        $sections = array_filter([
            'eventDetailsSection' => 'Details',
            'eventDateSection' => 'Date and place',
            'eventAttendSection' => 'Who can attend',
            'eventRegistrationSection' => 'Registration and prices',
            'eventAccessSection' => $accessChoices !== null ? 'Access' : null,
            'eventPaySection' => $payShown ? 'Instructor pay' : null,
            'eventLinksSection' => 'Links and posting',
            'eventPictureSection' => $pictureApart ? 'Picture' : null,
            'eventPeopleSection' => 'People',
        ], is_string(...));
        foreach ($runRanges === null ? [] : [EventRange::ThisAndFollowing->value => $runRanges->thisAndFollowing, EventRange::AllEvents->value => $runRanges->allEvents] as $range => $rangeCount) {
            if ($rangeCount !== null && $rangeCount->events > 0) {
                $saves[] = ['name' => EventInput::SAVE_RANGE, 'value' => $range, 'words' => 'Save '.($rangeCount->events === 1 ? '1 event' : $rangeCount->events.' events'), 'shownWhen' => 'range:'.$range, 'testid' => 'saveRange-'.$range];
            }
        }
    }
    // What the sections Who can attend and Registration and prices share with Details (App\Support\Admin\Events\EventDetailsDrawn).
    $now = EventDetailsDrawn::now(request(), $faults, $form, $typedKept, $values);
    $courseNow = EventDetailsDrawn::courseNow($now('courseId'), $factsArguments['courseLeftLabel'], $offeredCourseIds);
    // The choice of which events of a run the form, and the box that cancels, are drawn with.
    $rangeNow = $runRanges === null ? null : EventDetailsDrawn::rangeChosen(request(), $runRanges, $faults, $form, ! $canceled);
    $cancelRangeNow = $runRanges === null ? null : EventDetailsDrawn::rangeChosen(request(), $runRanges, $faults, ShowEvent::CANCEL_FORM);
    $fault = static fn (string $field): ?string => $faults->fieldFor($form, $field);
@endphp
<x-layouts.admin :title="$title">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/orderRows.js?v={{ (int) filemtime(public_path('assets/orderRows.js')) }}" defer></script>
        <script src="/assets/seatLimits.js?v={{ (int) filemtime(public_path('assets/seatLimits.js')) }}" defer></script>
        <script src="/assets/pillsField.js?v={{ (int) filemtime(public_path('assets/pillsField.js')) }}" defer></script>
        <script src="/assets/copy.js?v={{ (int) filemtime(public_path('assets/copy.js')) }}" defer></script>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
        @include('admin.documents.editorAssets')
    </x-slot:scripts>
    @if ($new && $hold)
        <x-record-head title="Book an area" :steps="$steps" :sections="$sections" part="eventHead" :form="ShowEvent::FORM_ID" save="Book the area" :save-why-off="$saveWhyOff" :changed="$faults->form === $form" />
    @elseif ($new)
        <x-record-head :title="$title" :steps="$steps" :sections="$sections" part="eventHead" :form="ShowEvent::FORM_ID" save="Create" :save-why-off="$saveWhyOff" :changed="$faults->form === $form" />
    @else
    <x-record-head :title="$event->title" :steps="$steps" :sections="$sections" part="eventHead" :form="ShowEvent::FORM_ID" :save-why-off="$saveWhyOff"
                   :discard="$here" :redraw="\App\Http\Controllers\Admin\Events\ShowEvent::SAVED" :changed="$faults->form === $form" :tone="EventWords::stateTone($event->state)" renews
                   :saves="$saves" :save-shown-when="$runRanges !== null ? 'range:'.EventRange::ThisEvent->value : null" :save-current="$rangeNow">
        <x-slot:line>
            <x-status :tone="EventWords::stateTone($event->state)" data-testid="state">{{ EventWords::state($event->state) }}</x-status>
            @if ($event->private)
                <x-status tone="neutral" data-testid="private">Private</x-status>
            @endif
            <span data-testid="eventType">{{ EventWords::type($event) }}</span>
        </x-slot:line>
        <x-slot:actions>
            @if ($actions->publish)
                <x-permitted-action item operation="publishEvent" label="Publish" testid="publishBox">
                    <x-confirm-action item id="publishEvent" testid="publishBox" label="Publish" title="Publish this event?" tone="primary" confirm="Publish it" :action="route('admin.events.publish', ['eventId' => $event->id, ...$fromList])" :keep="$here" :target="\App\Http\Controllers\Admin\Events\ShowEvent::PUBLISHED"
                                      :etag="RecordTags::forForm(request(), ShowEvent::PUBLISH_FORM, $event->etag)">
                        <x-slot:fields>
                            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $publishKey }}">
                        </x-slot:fields>
                        <p class="mb-2">It goes on the calendar for {{ strtolower(EventWords::audience($event->whoCanCome->audience)) }}.</p>
                        <p class="mb-0">A published event is never taken back: from then on it can only be canceled.</p>
                    </x-confirm-action>
                </x-permitted-action>
            @endif
            @if ($actions->startFrom)
                <x-dropdown.item :href="route('admin.events.new', ['from' => $event->id])" testid="duplicateEvent" operation="createEvent">Duplicate</x-dropdown.item>
            @endif
            @if ($actions->cancel)
                <x-dropdown.divider />
                <x-permitted-action item operation="cancelEvent" label="Cancel the event" testid="cancelBox">
                    <x-confirm-action item id="cancelEvent" testid="cancelBox" label="Cancel the event" title="Cancel this event?" confirm="Cancel event" :action="route('admin.events.cancel', ['eventId' => $event->id, ...$fromList])" :keep="$here" :opens="$cancelRefusal !== null" :target="\App\Http\Controllers\Admin\Events\ShowEvent::SAVED"
                                      :etag="RecordTags::forForm(request(), ShowEvent::CANCEL_FORM, $event->etag)" :confirmShownWhen="$runRanges !== null ? 'range:'.EventRange::ThisEvent->value : null" :confirmCurrent="$cancelRangeNow">
                        <x-slot:fields>
                            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $cancelKey }}">
                        </x-slot:fields>
                        @if ($runRanges !== null)
                            <x-slot:actions>
                                @foreach ([EventRange::ThisAndFollowing->value => $runRanges->thisAndFollowing, EventRange::AllEvents->value => $runRanges->allEvents] as $range => $rangeCount)
                                    @if ($rangeCount !== null && $rangeCount->events > 0)
                                        <x-button variant="danger" :testid="'cancelRange-'.($range)" :shown-when="'range:'.$range" :current="$cancelRangeNow">@if ($rangeCount->events === 1) Cancel 1 event @else Cancel {{ $rangeCount->events }} events @endif</x-button>
                                    @endif
                                @endforeach
                            </x-slot:actions>
                        @endif
                        @if ($cancelRefusal !== null)
                            <div data-testid="cancelRefused"><x-refusal :refusal="$cancelRefusal" /></div>
                        @endif
                        @if ($runRanges !== null)
                            @include('admin.events.rangeChoice', ['form' => ShowEvent::CANCEL_FORM, 'ranges' => $runRanges, 'nothingLeft' => 'Nothing left to cancel'])
                            @foreach ([EventRange::ThisEvent->value => $runRanges->thisEvent, EventRange::ThisAndFollowing->value => $runRanges->thisAndFollowing, EventRange::AllEvents->value => $runRanges->allEvents] as $range => $rangeCount)
                                @if ($rangeCount !== null && $rangeCount->events > 0 && $rangeCount->people > 0)
                                    <x-fits as="p" :when="'range:'.$range" :current="$cancelRangeNow" :data-testid="'cancelPeople-'.$range">{{ $rangeCount->people === 1 ? '1 registered person' : $rangeCount->people.' registered people' }} will be told and refunded.</x-fits>
                                @endif
                            @endforeach
                        @else
                            <p>It frees its area. A published event stays on the calendar, marked canceled with your reason, until it is over. This cannot be undone.</p>
                        @endif
                        <x-field :form="ShowEvent::CANCEL_FORM" :faults="$faults" field="reason" label="Reason" type="textarea" required hint="People read it on the calendar." />
                    </x-confirm-action>
                </x-permitted-action>
            @endif
        </x-slot:actions>
    </x-record-head>
    @endif

    <div class="mh-record">
        @if ($new)
            <p class="text-secondary mh-record__line" data-testid="newEventLine">
                @if ($from !== null)
                    Starting from {{ $from->title }}: what you leave empty is taken from it, all but its meetings.
                @elseif ($hold)
                    A private use of an area. It books the area, and only admins see it.
                @else
                    It is created as a draft, which nobody else sees until it is published.
                @endif
            </p>
        @else
        @if ($publishRefusal !== null)
            <div data-testid="publishRefused">@include('admin.shared.formRefusal', ['form' => ShowEvent::PUBLISH_FORM, 'asNotice' => true])</div>
        @endif
        @if ($cancelRefusal !== null && ! $actions->cancel)
            <div data-testid="cancelRefused">@include('admin.shared.formRefusal', ['form' => ShowEvent::CANCEL_FORM, 'asNotice' => true])</div>
        @endif
        <div id="eventNotices" data-mh-part>
            @if ($pictureNotSaved !== null)
                <x-alert tone="danger" data-mh-notice data-testid="pictureNotSaved">{{ $pictureNotSaved }}</x-alert>
            @endif
            @if ($taxClassesNotSaved !== null)
                <x-alert tone="danger" data-mh-notice data-testid="taxClassesNotSaved">{{ $taxClassesNotSaved }}</x-alert>
            @endif
            @if ($event->cancellation !== null)
                <x-alert tone="danger" title="Canceled" role="status" data-testid="canceled">
                    <p class="mb-1">{{ $event->cancellation->reason }}</p>
                    <p class="mb-0 text-secondary">Canceled <x-moment :at="$event->cancellation->canceledAt" />.</p>
                </x-alert>
            @endif
            @if ($event->move !== null)
                <x-alert tone="warning" title="Moved after it was published" data-testid="moved">
                    <p class="mb-1">{{ $event->move->reason }}</p>
                    <p class="mb-0 text-secondary">Moved <x-moment :at="$event->move->movedAt" />.</p>
                </x-alert>
            @endif
            @if ($event->pendingChangeRequest !== null && ChangeRequestWords::anInstructors($event->pendingChangeRequest->type) !== null)
                <x-alert tone="info" data-testid="changeRequestPending">
                    <a href="{{ route('admin.events.changeRequests.show', ['eventId' => $event->id, 'eventChangeRequestId' => $event->pendingChangeRequest->id, ...$requestFrom]) }}">{{ ChangeRequestWords::anInstructors($event->pendingChangeRequest->type) }}</a>
                </x-alert>
            @endif
            @if ($event->over && $event->cancellation === null)
                <x-alert tone="info" data-testid="over">Its last meeting has ended.</x-alert>
            @endif
        </div>
        @endif

        <div id="eventDetails" data-mh-part>
            <form id="{{ ShowEvent::FORM_ID }}" class="mh-record__form" method="post" action="{{ $new ? route('admin.events.create') : route('admin.events.change', ['eventId' => $event->id, ...$fromList]) }}" enctype="multipart/form-data"
                  data-mh-file-not-arrived="{{ app(\App\Support\Kit\FileUploads::class)->notArrived() }}" @if ($new) data-mh-page @else data-mh-target="{{ \App\Http\Controllers\Admin\Events\ShowEvent::SAVED }}" @endif data-testid="{{ $new ? 'eventForm' : 'eventFactsForm' }}">
                @csrf
                @if ($new)
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
                    <input type="hidden" name="{{ CreateEvent::REPEAT_KEY }}" value="{{ $repeatKey }}">
                    @if ($from !== null)
                        <input type="hidden" name="fromEventId" value="{{ $from->id }}">
                    @endif
                    @if ($hold)
                        <input type="hidden" name="hold" value="1">
                    @endif
                    @if ($course !== null)
                        <input type="hidden" name="course" value="{{ $course }}">
                    @endif
                    @if (($values['waitlistMode'] ?? '') !== '')
                        <input type="hidden" name="{{ EventInput::DRAWN }}[waitlistMode]" value="{{ $values['waitlistMode'] }}">
                    @endif
                @else
                    @method('PATCH')
                    <x-record-tag :etag="$etag" />
                    @foreach ($fromList as $field => $value)
                        <input type="hidden" name="{{ $field }}" value="{{ $value }}">
                    @endforeach
                    @if ($timesOpen)
                        {{-- The key the repeat is sent with stands before every section, so a key drawn anew is no change of a field. It is sent where the times are, and off where they are. --}}
                        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}" @disabled($ownWhyOff !== null || $canceled)>
                    @endif
                @endif
                @if ($refusal !== null && ! $pictureOnly && ! $doubleBooked)
                    <div class="mh-record__refusal" data-testid="eventRefused"><x-refusal :refusal="$refusal" /></div>
                    @unless ($new)
                        <x-changed-since :refusal="$refusal" :current="route('admin.events.show', ['eventId' => $event->id])" />
                    @endunless
                @endif
                @if (! $new && $othersSaved)
                    <x-alert tone="info" data-testid="othersSaved">{{ $othersSaved }}</x-alert>
                @endif
                @foreach ($notices ?? [] as $notice)
                    <x-alert tone="warning" role="alert" data-testid="savedNotice">{{ $notice }}</x-alert>
                @endforeach
                @if ($runRanges !== null)
                    @include('admin.events.rangeChoice', ['form' => $form, 'ranges' => $runRanges, 'nothingLeft' => 'Nothing left to change', 'thisEventOpen' => ! $canceled])
                @endif
                <fieldset class="mh-record__fields" data-testid="eventFields">
                    <x-record-section id="eventDetailsSection" title="Details" testid="sectionDetails">
                        @unless ($new)
                            @foreach ($values as $field => $value)
                                <input type="hidden" name="{{ EventInput::DRAWN }}{{ collect(explode('.', $field))->map(fn (string $part): string => '['.$part.']')->implode('') }}" value="{{ $value }}">
                            @endforeach
                        @endunless
                        <x-card title="What it is" id="eventWhatTitle" testid="description" :level="3">
                            <fieldset @disabled($ownWhyOff !== null || $canceled) data-testid="eventOwnFields">
                                @include('admin.events.facts', [
                                    ...$factsArguments,
                                    'parts' => ['course', 'facts', 'private', 'note'],
                                    'form' => $form, 'values' => $values, 'courses' => $courses, 'categories' => $categories,
                                    'classCourse' => $classCourse, 'typedKept' => $typedKept,
                                ])
                                @if ($ownWhyOff !== null)
                                    <div class="form-hint mb-3" data-testid="eventNoPermission">{{ $ownWhyOff }}</div>
                                @endif
                            </fieldset>
                        </x-card>
                        <x-slot:side>
                            @if (! $pictureApart)
                                <x-card title="Picture" id="eventPictureTitle" testid="eventPictureCard" :level="3">
                                    @if (! $isClass)
                                        <x-fits as="fieldset" :disabled="$ownWhyOff !== null || $canceled" class="mb-3" data-testid="eventPictureFields" :when="$pictureWhen" :current="$courseNow">
                                            <legend class="visually-hidden">Picture</legend>
                                            @unless ($new)
                                                {{-- The picture drawn, which the Save never reads, so a picture changed since is a field drawn otherwise and no new tag is taken over it. --}}
                                                <input type="hidden" name="{{ EventPictureInput::DRAWN_FIELD }}" value="{{ $event->picture?->id ?? '' }}">
                                            @endunless
                                            @if ($new)
                                            @elseif ($event->picture !== null)
                                                <x-picture class="mh-event-picture mh-event-picture--thumb mb-2" :picture="$event->picture" :alt="$event->title" testid="eventPictureNow" />
                                            @else
                                                <p class="text-secondary" data-testid="noPicture">{{ EventWords::NO_PICTURE }}</p>
                                            @endif
                                            <x-field id="eventFacts-picture" :field="EventPictureInput::FILE_FIELD" label="Picture" type="file" :picture="\App\Enums\PictureField::EventPicture" camera-testid="eventPictureCamera" hint="A PNG, JPEG, GIF or WebP picture."
                                                     :error="$faults->fieldFor($form, EventPictureInput::FILE_FIELD)" />
                                            @if (! $new && $event->picture !== null)
                                                <div class="mt-3">
                                                    <x-field field="removePicture" :name="EventPictureInput::REMOVE_FIELD" id="eventFacts-removePicture" :label="EventWords::REMOVE_PICTURE" type="checkbox" value="1" :checked="old(EventPictureInput::REMOVE_FIELD) === '1'" testid="removePicture" />
                                                </div>
                                            @endif
                                        </x-fits>
                                    @endif
                                    @include('admin.events.classPicture', ['classCourses' => $classCourses, 'courseNow' => $courseNow])
                                </x-card>
                            @endif
                            @unless ($new)
                            <x-card title="About" id="eventAboutTitle" testid="about" :level="3">
                                <dl class="row mb-0 text-secondary">
                                    <dt class="col-5">Type</dt><dd class="col-7" data-testid="aboutType">{{ EventWords::type($event) }}</dd>
                                    <dt class="col-5">Created</dt><dd class="col-7"><x-moment :at="$event->createdAt" /></dd>
                                    <dt class="col-5">Published</dt><dd class="col-7 mb-0" data-testid="aboutPublished">@if ($event->publishedAt !== null)<x-moment :at="$event->publishedAt" />@else Not published @endif</dd>
                                </dl>
                            </x-card>
                            @endunless
                        </x-slot:side>
                    </x-record-section>

                    <x-record-section id="eventDateSection" title="Date and place" testid="sectionDate">
                        <x-card title="Date and time" id="eventTimesTitle" testid="dateCard" :level="3">
                            @include('admin.events.dateAndPlace', ['parts' => ['times'], 'event' => $event, 'form' => $form, 'faults' => $faults, 'timesOpen' => $timesOpen, 'timesSaved' => $timesSaved, 'areas' => $areas, 'ownWhyOff' => $ownWhyOff, 'closed' => $canceled, 'typedStart' => $typedStart ?? null, 'firstAreas' => $firstAreas ?? []])
                        </x-card>
                        <x-slot:side>
                            <x-card title="Location" id="eventPlaceTitle" testid="place" :level="3">
                                @include('admin.events.dateAndPlace', ['parts' => ['place'], 'event' => $event, 'form' => $form, 'faults' => $faults, 'timesOpen' => $timesOpen, 'timesSaved' => $timesSaved, 'areas' => $areas, 'ownWhyOff' => $ownWhyOff, 'closed' => $canceled, 'values' => $values, 'leftLabel' => $from !== null ? 'As in the event it starts from' : 'Not yet'])
                            </x-card>
                        </x-slot:side>
                    </x-record-section>

                    <x-record-section id="eventAttendSection" title="Who can attend" testid="sectionAttend">
                        <x-card title="Who can come" id="eventWhoTitle" testid="whoCard" :level="3">
                            <fieldset @disabled($ownWhyOff !== null || $canceled) data-testid="eventWhoFields">
                                @if ($isClass && $courseFacts !== null)
                                    <x-fits data-testid="classCourseWho" :when="$choice['classPricesWhen']" :current="$courseNow">
                                        @include('admin.events.whoCanAttend', ['form' => $form, 'faults' => $faults, 'now' => $now, 'fault' => $fault, 'courseFacts' => $courseFacts, 'courseFactsId' => $courseFactsId, 'group' => null, 'fromLabel' => $fromLabel])
                                    </x-fits>
                                @elseif ($isClass)
                                    <p class="form-hint mb-0" data-testid="classCourseWho">Who can attend a class is its course's.</p>
                                @else
                                    <x-fits data-testid="generalWho" :when="$choice['ownPricesWhen']" :current="$courseNow">
                                        @include('admin.events.whoCanAttend', ['form' => $form, 'faults' => $faults, 'now' => $now, 'fault' => $fault, 'courseFacts' => null, 'courseFactsId' => null, 'group' => $new ? $newWhoCanCome : $event->whoCanCome, 'fromLabel' => $fromLabel])
                                    </x-fits>
                                @endif
                                @if ($choice['courseLineWhen'] !== null)
                                    <x-fits as="p" class="form-hint mb-0" :when="$choice['courseLineWhen']" :current="$courseNow">Who can attend a class is its course's.</x-fits>
                                @endif
                            </fieldset>
                        </x-card>
                        @unless ($new)
                        <x-slot:side>
                            <x-card title="What it asks" id="eventAsksTitle" testid="asks" :level="3">
                                @if (($event->asks ?? []) !== [])
                                    <ul class="mb-0">
                                        @foreach ($event->asks ?? [] as $ask)
                                            <li>{{ $ask->words }}</li>
                                        @endforeach
                                    </ul>
                                @else
                                    <p class="mb-0">Nothing is required of a person who attends.</p>
                                @endif
                            </x-card>
                        </x-slot:side>
                        @endunless
                    </x-record-section>

                    <x-record-section id="eventRegistrationSection" title="Registration and prices" testid="sectionRegistration">
                        <x-card title="Registration" id="eventRegistrationTitle" testid="registrationCard" :level="3">
                            <fieldset @disabled($ownWhyOff !== null || $canceled) data-testid="eventPriceFields">
                                @include('admin.events.registrationAndPrices', ['parts' => ['registration', 'prices', 'terms', 'guests'], 'form' => $form, 'faults' => $faults, 'now' => $now, 'fault' => $fault, 'values' => $values, 'fromLabel' => $fromLabel, 'terms' => $termsDrawn,
                                    'classCourse' => $classCourse, 'classPricesWhen' => $choice['classPricesWhen'], 'ownPrices' => $ownPrices, 'ownPricesWhen' => $choice['ownPricesWhen'], 'courseNow' => $courseNow, 'levels' => $levels, 'classEvent' => ! $new && $isClass ? $event : null, 'currency' => $currency ?? '',
                                    'taxChoices' => $taxChoices, 'classTaxClasses' => $classTaxClasses, 'termsNoPermission' => $ownWhyOff !== null])
                            </fieldset>
                        </x-card>
                        @if (! $new || $itemRows !== null)
                        <x-slot:side>
                            @unless ($new)
                                <x-card title="Seats" id="eventSeatsTitle" part="eventSeats" testid="seatsCard" :level="3">
                                    <p class="mb-0" data-testid="seats">{{ EventWords::seats($event) }}</p>
                                </x-card>
                            @endunless
                            @if ($itemRows !== null)
                                {{-- A new event's Store items are a general event's alone, so they follow its choice of course. --}}
                                <x-fits :when="$new ? $choice['ownPricesWhen'] : null" :current="$courseNow" data-testid="eventItems">
                                    <x-card title="Store items" id="eventItemsTitle" testid="itemsCard" :level="3">
                                        <fieldset @disabled($ownWhyOff !== null || $canceled) data-testid="eventItemFields">
                                            @include('admin.events.registrationAndPrices', ['parts' => ['items'], 'form' => $form, 'itemRows' => $itemRows, 'itemsListed' => $itemsListed, 'itemsWhyOff' => $itemsWhyOff])
                                        </fieldset>
                                    </x-card>
                                </x-fits>
                            @endif
                        </x-slot:side>
                        @endif
                    </x-record-section>

                    @if ($accessChoices !== null)
                        <x-record-section id="eventAccessSection" title="Access" card testid="sectionAccess">
                            @include('admin.events.access', ['access' => $accessNow, 'form' => $form, 'accessChoices' => $accessChoices, 'accessWhyOff' => $ownWhyOff, 'closed' => $canceled, 'registrationNow' => $now('registration')])
                        </x-record-section>
                    @endif

                    @if ($payShown)
                        <x-record-section id="eventPaySection" title="Instructor pay" card testid="sectionPay">
                            @if ($pay !== null)
                                @include('admin.events.instructorPay', ['form' => $form, 'pay' => $pay, 'runRanges' => $runRanges, 'rangeNow' => $rangeNow, 'otherRange' => $otherRange])
                            @else
                                @include('admin.instructorPay.card', ['pay' => $payCard, 'bare' => true])
                            @endif
                        </x-record-section>
                    @endif

                    @if (isset($sections['eventLinksSection']))
                    <x-record-section id="eventLinksSection" title="Links and posting" testid="sectionLinks">
                        <x-card title="Links" id="eventLinksTitle" testid="linksCard" :level="3">
                            @if ($isClass && (! $new || $classCourse instanceof Course))
                                @php($courseDocuments = $new ? $classCourse->documents : $event->documents ?? [])
                                <div class="mb-3" data-testid="eventDocuments">
                                    <span class="form-label d-block">From its course</span>
                                    @if ($courseDocuments === [])
                                        <p class="text-secondary mb-0">None.</p>
                                    @else
                                        @include('portal.documents.carried', ['documents' => $courseDocuments, 'links' => [], 'layout' => 'lines', 'testid' => 'eventDocumentList'])
                                    @endif
                                </div>
                            @endif
                            @if ($links !== null)
                                @include('admin.events.linksAndPosting', ['parts' => ['links'], 'form' => $form, 'faults' => $faults, 'links' => $links, 'linksWhyOff' => $linksOff, 'closed' => $canceled])
                            @endif
                        </x-card>
                        @if (! $new || $listingChoices !== null)
                        <x-slot:side>
                            <x-card title="Where it is posted" id="eventPostingTitle" testid="postingCard" :level="3">
                                <fieldset @disabled($ownWhyOff !== null || $canceled) data-testid="eventOwnFieldsAfter">
                                    @include('admin.events.linksAndPosting', ['parts' => ['posting'], 'form' => $form, 'faults' => $faults, 'links' => null, 'linksWhyOff' => null, 'courses' => $courses, 'typedKept' => $typedKept, 'runRanges' => $runRanges, 'rangeNow' => $rangeNow, 'courseNow' => $courseNow, 'listingChoices' => $listingChoices,
                                        'drawn' => ! $new, 'leftGeneral' => $new && $from !== null && $from->course === null])
                                </fieldset>
                                @unless ($new)
                                    @include('admin.events.listings.card')
                                @endunless
                            </x-card>
                        </x-slot:side>
                        @endif
                    </x-record-section>
                    @endif

                    @if ($new)
                        {{-- Who teaches it, named on the form and set once it is made; the other cards of People are of an event that exists. --}}
                        <x-record-section id="eventPeopleSection" title="People" testid="sectionPeople">
                            <x-card title="Instructors" id="eventInstructorsTitle" testid="instructors" :level="3">
                                <fieldset @disabled($ownWhyOff !== null) data-testid="eventInstructorFields">
                                    @if ($instructorsCourse !== null)
                                        <x-pills-field :form="$form" :faults="$faults" :field="CreateEvent::INSTRUCTORS" :name="CreateEvent::INSTRUCTORS" label="Instructors" :search="route('admin.picks.courseInstructors', [\App\Support\Kit\Pills::WITHIN => $instructorsCourse])" add-label="+ Add an instructor"
                                                       :no-permission="$instructorsWhyOff !== null" hint="Who teaches it, among its course's instructors." testid="eventInstructorPicks" />
                                    @else
                                        {{-- The line follows the course chosen in Details: a general event's searches the roll, a class's its course's instructors. --}}
                                        @php($generalWhen = 'courseId:'.($factsArguments['courseLeftLabel'] !== null ? ' ' : '').EventInput::NO_COURSE)
                                        <x-fits as="fieldset" :when="$generalWhen" :enabled-when="$generalWhen" :current="$courseNow" data-testid="eventInstructorsGeneral">
                                            <x-pills-field :form="$form" :faults="$faults" :field="CreateEvent::INSTRUCTORS" :name="CreateEvent::INSTRUCTORS" label="Instructors" :search="route('admin.picks.people')" add-label="+ Add an instructor"
                                                           :no-permission="$instructorsWhyOff !== null" hint="Who teaches it." testid="eventInstructorPicks" />
                                        </x-fits>
                                        @foreach ($offeredCourseIds as $offeredCourseId)
                                            <x-fits as="fieldset" :when="'courseId:'.$offeredCourseId" :enabled-when="'courseId:'.$offeredCourseId" :current="$courseNow" :data-testid="'eventInstructorsOf'.$offeredCourseId">
                                                <x-pills-field :form="$form" :faults="$faults" :field="CreateEvent::INSTRUCTORS" :name="CreateEvent::INSTRUCTORS" label="Instructors" :search="route('admin.picks.courseInstructors', [\App\Support\Kit\Pills::WITHIN => $offeredCourseId])" add-label="+ Add an instructor"
                                                               :no-permission="$courseInstructorsWhyOff !== null" hint="Who teaches it, among its course's instructors." :id="$form.'-instructorsOf'.$offeredCourseId" testid="eventCourseInstructorPicks" />
                                            </x-fits>
                                        @endforeach
                                        <noscript>
                                            <x-button small :name="CreateEvent::SHOW_COURSE" value="1" formnovalidate testid="showCourseInstructors">Show the course's instructors</x-button>
                                        </noscript>
                                    @endif
                                </fieldset>
                            </x-card>
                        </x-record-section>
                    @endif
                </fieldset>
            </form>
        </div>

        @unless ($new)
        <div id="eventPeople" data-mh-part>
            @if ($pictureApart)
                <x-record-section id="eventPictureSection" title="Picture" testid="sectionPicture">
                    <x-card title="Picture" id="eventCanceledPictureTitle" testid="eventPicture" :level="3">
                        @if ($event->picture !== null)
                            <x-picture class="mh-event-picture mh-event-picture--small" :picture="$event->picture" :alt="$event->title" testid="eventPictureImage" />
                        @else
                            <p class="text-secondary mb-0" data-testid="noPicture">{{ EventWords::NO_PICTURE }}</p>
                        @endif
                        <div class="d-flex flex-wrap gap-2 mt-2">
                            @if ($event->picture !== null)
                                <x-permitted-action operation="removeEventPicture" :relationships="$relationships" label="Remove the picture" testid="removeEventPicture" small>
                                    <x-confirm-action id="removeEventPicture" testid="removeEventPicture" label="Remove the picture" title="Remove the picture?" confirm="Remove" method="delete" small
                                                      :action="route('admin.events.removePicture', ['eventId' => $event->id, ...$fromList])" :keep="$here" :target="\App\Http\Controllers\Admin\Events\ShowEvent::PICTURE"
                                                      :etag="RecordTags::forForm(request(), RemoveEventPicture::FORM, $event->etag)">
                                        <p>It is no longer shown on the event's page or the calendar.</p>
                                    </x-confirm-action>
                                </x-permitted-action>
                            @endif
                            <x-permitted-action operation="setEventPicture" :when="false" label="Set a picture" testid="setEventPicture" small :words="EventWords::CANCELED_PICTURE" />
                        </div>
                        @if ($faults->refusalFor(RemoveEventPicture::FORM) !== null)
                            <div class="mt-2" data-testid="removeEventPictureRefused"><x-refusal :refusal="$faults->refusalFor(RemoveEventPicture::FORM)" /></div>
                        @endif
                    </x-card>
                </x-record-section>
            @endif
            <x-record-section id="eventPeopleSection" title="People" testid="sectionPeople">
                @include('admin.events.instructors')
                @include('admin.events.registrations')
                @if ($accessLog !== null)
                    @include('admin.events.accessLog')
                @endif
                @include('admin.events.waitlist')
                @include('admin.events.holds')
                @include('hardware.tablet.card', ['tablets' => $tablets])
            </x-record-section>
        </div>
        @include('admin.events.glance')
        @endunless
    </div>
</x-layouts.admin>
