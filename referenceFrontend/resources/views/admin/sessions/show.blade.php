{{--
    One session's page, which is its form (App\Http\Controllers\Admin\Sessions\ShowSession, ADM-1, W-39, W-54,
    EVT-1, EVT-8, EVT-15, D317), for a session of a class and of a session, under its head (<x-record-head>, the
    part #eventHead, marked `renews`), which stays in view: the way back and stepping ($steps), the title, its
    program's name with its day beside it, in its line the session's status in its tone, "Private" where it
    is and its type; Save, which sends the form, and for a session of a run one Save for each choice of Which
    sessions, each carrying the count the read answered ($session->ranges), "Save 4 sessions", and shown while
    its choice is chosen; Discard and "Unsaved changes"; and More. Save is drawn disabled with $saveWhyOff
    where no group is open to the person, or the session is canceled. More holds, as $actions offers them for
    the session's state (App\Support\Admin\Sessions\SessionActions), each drawn disabled where the person
    may not make its call: Publish behind its box, which says who will see it and that it is never taken back;
    Duplicate, a link to the page that makes a session from this one; and, under a divider, Cancel the
    session, with its reason, and for a session of a run which sessions (admin.sessions.rangeChoice) with
    the button of each and how many will be told and refunded. $publishKey and $cancelKey are the boxes'
    idempotency keys; each carries the session's tag.

    Under the head, in a part of its own that holds no field (#eventNotices): Canceled, with its reason and
    its moment; Moved after it was published; the line that leads to an instructor's request that waits;
    "It has ended."; and the notice that a new program's picture was not saved.

    The part #eventDetails holds the form (#eventForm, PATCH to admin.sessions.change, acting in place and
    redrawing ShowSession::SAVED), with the token, $etag, the idempotency key the repeat is sent with, the
    form's refusal, the line of what was saved ($othersSaved), $notices, and for a session of a run Which
    sessions, all standing before its first section. Its sections:
    - Details: What it is (admin.sessions.facts): the program as words with Open the program, whether it is
      private (on a session not published) and its note; beside it Set on the program
      (admin.sessions.programFacts), the program's facts read only, and About: the type, Created and Published.
    - Date and place (admin.sessions.dateAndPlace): Date and time, with Repeat and the line of a run; beside it
      Location, with a double booking's words and Book anyway, and on a published session Reason.
    - Registration and cancellation (admin.sessions.registrationAndPrices): how a person comes, the line that
      prices and seats are the program's, the session's own terms, the guests each person may bring and when
      a seat frees; beside it the seats as text, a part of their own (#eventSeats), and What it asks, in the
      server's words.
    - Access (admin.sessions.access), where the read gives it.
    - Instructor pay, for a session of a class: the group's fields (admin.sessions.instructorPay), or where the
      group is not drawn the arrangement as words (admin.instructorPay.card).
    - Links and posting: its program's documents, then its program's links, read only, with a line that they are
      set on the program, over the session's own links; beside it Post to
      (admin.sessions.listings.choices) and where it is posted (admin.sessions.listings.card, #eventListings).
    Each group is drawn disabled with the kit's sentence where $open says it is not open to the person, and is
    then not sent. A canceled session draws every group disabled.

    After the form, in the part #eventPeople, the section People: who teaches it
    (admin.sessions.instructors, whose Add and Remove redraw the form too where $instructorsRedrawForm says
    it draws Instructor pay), who is registered, who came in on its passes ($accessLog), who is waiting, the
    seats held and the check-in tablets. Beside the sections, the At a glance column (admin.sessions.glance).

    With $session null it is New session (App\Http\Controllers\Admin\Sessions\ShowNewSession): New session,
    Duplicate ($from), Book an area ($hold) or Schedule a session ($programFixed), under the same head with
    Back alone ($steps), its button, Create or Book the area, which can be pressed from the start, drawn
    disabled with $saveWhyOff where the person may not make a session, and neither More nor Discard. A line
    under the head says what the page makes, and where the last Create made a new program and the session was
    refused, that ($programMade). Its form (#eventForm, POST to admin.sessions.create, sent as a page and as a
    file for a new program's picture) carries its idempotency keys, the session's, a new program's and the
    repeat's ($repeatKey), and the same sections: Details with the Program first, a combobox with New
    program… its last row, which unfolds the new program's fields, then This session, and beside it the
    program's facts where the program is known, in a part of their own (ShowSession::PROGRAM_FACTS) that a
    pick in the combobox draws again in place for the program picked, with Instructors
    (ShowSession::INSTRUCTOR_PICKS), so the facts and the search of a class's instructors follow the pick; Date and place; Registration and cancellation, the
    session's terms behind Use the program's terms; Access from what it starts with ($newAccess); Links and
    posting, the links typed ($links, $linksWhyOff) and Post to, which Book an area does not draw; and People
    with Instructors alone, a line of pills among a class's instructors (admin.picks.programInstructors,
    $instructorsProgram) or from the roll (admin.picks.people), drawn without its add control and the kit's
    sentence where $instructorsWhyOff says so, with Show the program's instructors to draw the page again for
    the program picked with script off.
--}}
@use('App\ApiClient\Program')
@use('App\ApiClient\SessionRange')
@use('App\ApiClient\SessionState')
@use('App\ApiClient\RefusalCode')
@use('App\Http\Controllers\Admin\Sessions\ChangeSession')
@use('App\Http\Controllers\Admin\Sessions\CreateSession')
@use('App\Http\Controllers\Admin\Sessions\SessionInput')
@use('App\Http\Controllers\Admin\Programs\PictureInput')
@use('App\Http\Controllers\Admin\Sessions\ShowSession')
@use('App\Support\Admin\Sessions\SessionDetailsDrawn')
@use('App\Support\Admin\Sessions\SessionWords')
@use('App\Support\Admin\Sessions\TermsForm')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\RecordTags')
@use('App\Support\Api\ShownRefusal')
@use('App\Support\Sessions\ChangeRequestWords')
@use('App\Support\Kit\NoPermission')
@inject('organization', 'App\Services\Admin\OrganizationTime')
@php
    $new = $session === null;
    $form = $new ? CreateSession::FORM : ChangeSession::FORM;
    $refusal = $faults->refusalFor($form);
    $doubleBooked = $refusal?->knownCode() === RefusalCode::AreaClash;
    $currency = $organization->organization()?->currency;
    $saves = [];
    $knownProgram = $program instanceof Program ? $program : null;
    if ($new) {
        // New session: New session, Duplicate ($from), Book an area ($hold) or Schedule a session ($programFixed).
        $here = null;
        $runRanges = null;
        $canceled = false;
        $published = false;
        $isClass = $knownProgram !== null && $knownProgram->type !== \App\ApiClient\ProgramType::Event;
        $title = $from !== null ? 'Duplicate the session' : ($hold ? 'Book an area' : 'New session');
        $values = $from !== null ? [] : [
            'programId' => $programChosen ?? '',
            'private' => $hold ? '1' : '0',
            'registration' => $hold ? \App\ApiClient\SessionRegistration::None->value : \App\ApiClient\SessionRegistration::Here->value,
            'agreementsAsked' => '1',
            'place.type' => $hold ? \App\ApiClient\SessionPlaceType::Area->value : '',
            'waitlistMode' => $organization->organization()?->waitlistMode->value ?? '',
        ];
        // A duplicate of a session in areas is in areas, booking the areas the session it starts from books, each
        // for the whole session (EVT-25), since a session's areas are sent with its times.
        $firstAreas = [];
        if ($from !== null && $from->place?->type === \App\ApiClient\SessionPlaceType::Area) {
            $values['place.type'] = \App\ApiClient\SessionPlaceType::Area->value;
            foreach ($from->areas ?? [] as $fromArea) {
                $firstAreas[] = ['areaId' => $fromArea->area->id, 'startsAt' => '', 'endsAt' => '', 'shownStartsAt' => '', 'shownEndsAt' => ''];
            }
        }
        $fromLabel = $from !== null ? 'Left unchosen, it is as in the session it starts from.' : null;
        $typedKept = true;
        $pictureOnly = PictureInput::isOfThePicture($refusal);
        $typedStart = $faults->form === $form && is_string(old('startsAt')) ? \App\Support\Admin\Sessions\RepeatStart::typed(old('startsAt'), $organization->zone()) : null;
        $ownWhyOff = $saveWhyOff;
        // A new session starts with its program's terms, each null for the organization's setting (EVT-1, EVT-7).
        $termsDrawn = ['closes' => $knownProgram?->registrationClosesHoursBefore, 'cancel' => $knownProgram?->cancelHoursBefore, 'refund' => $knownProgram?->cancellationFeePercent];
        $sections = array_filter([
            'eventDetailsSection' => 'Details',
            'eventDateSection' => 'Date and place',
            'eventRegistrationSection' => 'Registration and cancellation',
            'eventAccessSection' => $accessChoices !== null ? 'Access' : null,
            'eventLinksSection' => 'Links and posting',
            'eventPeopleSection' => 'People',
        ], is_string(...));
        $linksOff = $linksWhyOff;
        $accessNow = $newAccess;
        $payShown = false;
    } else {
        $from = null;
        $hold = false;
        $programFixed = null;
        $title = SessionWords::title($session, $organization->zone());
        $here = route('admin.sessions.show', ['sessionId' => $session->id, ...$fromList]);
        $runRanges = $session->ranges !== null && $session->ranges->thisAndFollowing !== null ? $session->ranges : null;
        $canceled = $session->state === SessionState::Canceled;
        $isClass = $session->type !== \App\ApiClient\ProgramType::Event;
        $published = $session->publishedAt !== null;
        $publishRefusal = $faults->refusalFor(ShowSession::PUBLISH_FORM);
        $cancelRefusal = $faults->refusalFor(ShowSession::CANCEL_FORM);
        $values = [
            'private' => $session->private ? '1' : '0',
            'registration' => $session->registration instanceof \BackedEnum ? $session->registration->value : (string) $session->registration,
            'guestLimit' => (string) ($session->guestLimit ?? 0),
            'waitlistMode' => $session->waitlistMode instanceof \BackedEnum ? $session->waitlistMode->value : (string) ($session->waitlistMode ?? ''),
            // When a seat frees follows the organization's way only where the read says so (EVT-31).
            SessionInput::WAITLIST_FOLLOWS => $session->waitlistModeOwn === false ? '1' : '0',
            'note' => $session->note ?? '',
        ];
        // The terms the session states, each left out of its read where it follows the organization's setting (EVT-7),
        // so the switch Use the organization's settings starts on where it states none.
        $termsDrawn = ['closes' => $session->registrationClosesHoursBefore, 'cancel' => $session->cancelHoursBefore, 'refund' => $session->cancellationFeePercent];
        $values += TermsForm::drawn($termsDrawn['closes'], $termsDrawn['cancel'], $termsDrawn['refund']);
        $pictureOnly = false;
        $typedKept = is_array(old(SessionInput::DRAWN));
        $fromLabel = null;
        // A canceled session's whole form is drawn disabled, and no group then says it is not the person's.
        $whyOff = static fn (bool $isOpen): ?string => $isOpen || $canceled ? null : NoPermission::WORDS;
        $ownWhyOff = $whyOff($open['own']);
        $linksOff = $whyOff($open['links']);
        $accessNow = $session->access;
        $sentRange = $refusal !== null ? old(SessionInput::RANGE) : null;
        $otherRange = $runRanges !== null && in_array($sentRange, [SessionRange::ThisAndFollowing->value, SessionRange::AllSessions->value], true);
        $payShown = $isClass && ($pay !== null || $payCard !== null);
        $sections = array_filter([
            'eventDetailsSection' => 'Details',
            'eventDateSection' => 'Date and place',
            'eventRegistrationSection' => 'Registration and cancellation',
            'eventAccessSection' => $accessChoices !== null ? 'Access' : null,
            'eventPaySection' => $payShown ? 'Instructor pay' : null,
            'eventLinksSection' => 'Links and posting',
            'eventPeopleSection' => 'People',
        ], is_string(...));
        foreach ($runRanges === null ? [] : [SessionRange::ThisAndFollowing->value => $runRanges->thisAndFollowing, SessionRange::AllSessions->value => $runRanges->allSessions] as $range => $rangeCount) {
            if ($rangeCount !== null && $rangeCount->sessions > 0) {
                $saves[] = ['name' => SessionInput::SAVE_RANGE, 'value' => $range, 'words' => 'Save '.($rangeCount->sessions === 1 ? '1 session' : $rangeCount->sessions.' sessions'), 'shownWhen' => 'range:'.$range, 'testid' => 'saveRange-'.$range];
            }
        }
    }
    // What the sections share with Details (App\Support\Admin\Sessions\SessionDetailsDrawn).
    $now = SessionDetailsDrawn::now(request(), $faults, $form, $typedKept, $values);
    // The choice of which sessions of a run the form, and the box that cancels, are drawn with.
    $rangeNow = $runRanges === null ? null : SessionDetailsDrawn::rangeChosen(request(), $runRanges, $faults, $form, ! $canceled);
    $cancelRangeNow = $runRanges === null ? null : SessionDetailsDrawn::rangeChosen(request(), $runRanges, $faults, ShowSession::CANCEL_FORM);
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
        <x-record-head title="Book an area" :steps="$steps" :sections="$sections" part="eventHead" :form="ShowSession::FORM_ID" save="Book the area" :save-why-off="$saveWhyOff" :changed="$faults->form === $form" />
    @elseif ($new)
        <x-record-head :title="$title" :steps="$steps" :sections="$sections" part="eventHead" :form="ShowSession::FORM_ID" save="Create" :save-why-off="$saveWhyOff" :changed="$faults->form === $form" />
    @else
    <x-record-head :title="$title" :steps="$steps" :sections="$sections" part="eventHead" :form="ShowSession::FORM_ID" :save-why-off="$saveWhyOff"
                   :discard="$here" :redraw="\App\Http\Controllers\Admin\Sessions\ShowSession::SAVED" :changed="$faults->form === $form" :tone="SessionWords::stateTone($session->state)" renews
                   :saves="$saves" :save-shown-when="$runRanges !== null ? 'range:'.SessionRange::ThisSession->value : null" :save-current="$rangeNow">
        <x-slot:line>
            <x-status :tone="SessionWords::stateTone($session->state)" data-testid="state">{{ SessionWords::state($session->state) }}</x-status>
            @if ($session->private)
                <x-status tone="neutral" data-testid="private">Private</x-status>
            @endif
            <span data-testid="eventType">{{ SessionWords::type($session) }}</span>
        </x-slot:line>
        <x-slot:actions>
            @if ($actions->publish)
                <x-permitted-action item operation="publishSession" label="Publish" testid="publishBox">
                    <x-confirm-action item id="publishSession" testid="publishBox" label="Publish" title="Publish this session?" tone="primary" confirm="Publish it" :action="route('admin.sessions.publish', ['sessionId' => $session->id, ...$fromList])" :keep="$here" :target="\App\Http\Controllers\Admin\Sessions\ShowSession::PUBLISHED"
                                      :etag="RecordTags::forForm(request(), ShowSession::PUBLISH_FORM, $session->etag)">
                        <x-slot:fields>
                            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $publishKey }}">
                        </x-slot:fields>
                        <p class="mb-2">It goes on the calendar for {{ strtolower(SessionWords::audience($session->whoCanCome->audience)) }}.</p>
                        <p class="mb-0">A published session is never taken back: from then on it can only be canceled.</p>
                    </x-confirm-action>
                </x-permitted-action>
            @endif
            @if ($actions->startFrom)
                <x-dropdown.item :href="route('admin.sessions.new', ['from' => $session->id])" testid="duplicateSession" operation="createSession">Duplicate</x-dropdown.item>
            @endif
            @if ($actions->cancel)
                <x-dropdown.divider />
                <x-permitted-action item operation="cancelSession" label="Cancel the session" testid="cancelBox">
                    <x-confirm-action item id="cancelSession" testid="cancelBox" label="Cancel the session" title="Cancel this session?" confirm="Cancel session" :action="route('admin.sessions.cancel', ['sessionId' => $session->id, ...$fromList])" :keep="$here" :opens="$cancelRefusal !== null" :target="\App\Http\Controllers\Admin\Sessions\ShowSession::SAVED"
                                      :etag="RecordTags::forForm(request(), ShowSession::CANCEL_FORM, $session->etag)" :confirmShownWhen="$runRanges !== null ? 'range:'.SessionRange::ThisSession->value : null" :confirmCurrent="$cancelRangeNow">
                        <x-slot:fields>
                            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $cancelKey }}">
                        </x-slot:fields>
                        @if ($runRanges !== null)
                            <x-slot:actions>
                                @foreach ([SessionRange::ThisAndFollowing->value => $runRanges->thisAndFollowing, SessionRange::AllSessions->value => $runRanges->allSessions] as $range => $rangeCount)
                                    @if ($rangeCount !== null && $rangeCount->sessions > 0)
                                        <x-button variant="danger" :testid="'cancelRange-'.($range)" :shown-when="'range:'.$range" :current="$cancelRangeNow">@if ($rangeCount->sessions === 1) Cancel 1 session @else Cancel {{ $rangeCount->sessions }} sessions @endif</x-button>
                                    @endif
                                @endforeach
                            </x-slot:actions>
                        @endif
                        @if ($cancelRefusal !== null)
                            <div data-testid="cancelRefused"><x-refusal :refusal="$cancelRefusal" /></div>
                        @endif
                        @if ($runRanges !== null)
                            @include('admin.sessions.rangeChoice', ['form' => ShowSession::CANCEL_FORM, 'ranges' => $runRanges, 'nothingLeft' => 'Nothing left to cancel'])
                            @foreach ([SessionRange::ThisSession->value => $runRanges->thisSession, SessionRange::ThisAndFollowing->value => $runRanges->thisAndFollowing, SessionRange::AllSessions->value => $runRanges->allSessions] as $range => $rangeCount)
                                @if ($rangeCount !== null && $rangeCount->sessions > 0 && $rangeCount->people > 0)
                                    <x-fits as="p" :when="'range:'.$range" :current="$cancelRangeNow" :data-testid="'cancelPeople-'.$range">{{ $rangeCount->people === 1 ? '1 registered person' : $rangeCount->people.' registered people' }} will be told and refunded.</x-fits>
                                @endif
                            @endforeach
                        @else
                            <p>It frees its area. A published session stays on the calendar, marked canceled with your reason, until it is over. This cannot be undone.</p>
                        @endif
                        <x-field :form="ShowSession::CANCEL_FORM" :faults="$faults" field="reason" label="Reason" type="textarea" required hint="People read it on the calendar." />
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
                    Starting from {{ SessionWords::title($from, $organization->zone()) }}: what you leave empty is taken from it, all but its date and time.
                @elseif ($hold)
                    A private use of an area. It books the area, and only admins see it.
                @else
                    It is created as a draft, which nobody else sees until it is published.@if ($programFixed === null) The program stands even where the session is refused; the page then says so and keeps the session's fields.@endif
                @endif
            </p>
            @if ($programMade !== null)
                <x-alert tone="info" data-testid="programMade">{{ $programMade }}</x-alert>
            @endif
        @else
        @if ($publishRefusal !== null)
            <div data-testid="publishRefused">@include('admin.shared.formRefusal', ['form' => ShowSession::PUBLISH_FORM, 'asNotice' => true])</div>
        @endif
        @if ($cancelRefusal !== null && ! $actions->cancel)
            <div data-testid="cancelRefused">@include('admin.shared.formRefusal', ['form' => ShowSession::CANCEL_FORM, 'asNotice' => true])</div>
        @endif
        <div id="eventNotices" data-mh-part>
            @if ($pictureNotSaved !== null)
                <x-alert tone="danger" data-mh-notice data-testid="pictureNotSaved">{{ $pictureNotSaved }}</x-alert>
            @endif
            @if ($session->cancellation !== null)
                <x-alert tone="danger" title="Canceled" role="status" data-testid="canceled">
                    <p class="mb-1">{{ $session->cancellation->reason }}</p>
                    <p class="mb-0 text-secondary">Canceled <x-moment :at="$session->cancellation->canceledAt" />.</p>
                </x-alert>
            @endif
            @if ($session->move !== null)
                <x-alert tone="warning" title="Moved after it was published" data-testid="moved">
                    <p class="mb-1">{{ $session->move->reason }}</p>
                    <p class="mb-0 text-secondary">Moved <x-moment :at="$session->move->movedAt" />.</p>
                </x-alert>
            @endif
            @if ($session->pendingChangeRequest !== null && ChangeRequestWords::anInstructors($session->pendingChangeRequest->type) !== null)
                <x-alert tone="info" data-testid="changeRequestPending">
                    <a href="{{ route('admin.sessions.changeRequests.show', ['sessionId' => $session->id, 'sessionChangeRequestId' => $session->pendingChangeRequest->id, ...$requestFrom]) }}">{{ ChangeRequestWords::anInstructors($session->pendingChangeRequest->type) }}</a>
                </x-alert>
            @endif
            @if ($session->over && $session->cancellation === null)
                <x-alert tone="info" data-testid="over">It has ended.</x-alert>
            @endif
        </div>
        @endif

        <div id="eventDetails" data-mh-part>
            <form id="{{ ShowSession::FORM_ID }}" class="mh-record__form" method="post" action="{{ $new ? route('admin.sessions.create') : route('admin.sessions.change', ['sessionId' => $session->id, ...$fromList]) }}" enctype="multipart/form-data"
                  data-mh-file-not-arrived="{{ app(\App\Support\Kit\FileUploads::class)->notArrived() }}" @if ($new) data-mh-page @else data-mh-target="{{ \App\Http\Controllers\Admin\Sessions\ShowSession::SAVED }}" @endif data-testid="{{ $new ? 'eventForm' : 'eventFactsForm' }}">
                @csrf
                @if ($new)
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
                    <input type="hidden" name="{{ CreateSession::REPEAT_KEY }}" value="{{ $repeatKey }}">
                    @if ($from !== null)
                        <input type="hidden" name="fromSessionId" value="{{ $from->id }}">
                    @endif
                    @if ($hold)
                        <input type="hidden" name="hold" value="1">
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
                        <x-changed-since :refusal="$refusal" :current="route('admin.sessions.show', ['sessionId' => $session->id])" />
                    @endunless
                @endif
                @if (! $new && $othersSaved)
                    <x-alert tone="info" data-testid="othersSaved">{{ $othersSaved }}</x-alert>
                @endif
                @foreach ($notices ?? [] as $notice)
                    <x-alert tone="warning" role="alert" data-testid="savedNotice">{{ $notice }}</x-alert>
                @endforeach
                @if ($runRanges !== null)
                    @include('admin.sessions.rangeChoice', ['form' => $form, 'ranges' => $runRanges, 'nothingLeft' => 'Nothing left to change', 'thisEventOpen' => ! $canceled])
                @endif
                <fieldset class="mh-record__fields" data-testid="eventFields">
                    <x-record-section id="eventDetailsSection" title="Details" testid="sectionDetails">
                        @unless ($new)
                            @foreach ($values as $field => $value)
                                <input type="hidden" name="{{ SessionInput::DRAWN }}{{ collect(explode('.', $field))->map(fn (string $part): string => '['.$part.']')->implode('') }}" value="{{ $value }}">
                            @endforeach
                        @endunless
                        <x-card title="What it is" id="eventWhatTitle" testid="description" :level="3">
                            <fieldset @disabled($ownWhyOff !== null || $canceled) data-testid="eventOwnFields">
                                @include('admin.sessions.facts', [
                                    'parts' => ['program', 'newProgram', 'private', 'note'],
                                    'form' => $form, 'faults' => $faults, 'values' => $values, 'now' => $now, 'program' => $program, 'session' => $session,
                                    'programFixed' => $programFixed, 'programChosen' => $programChosen ?? null, 'programKey' => $programKey ?? '', 'privateOffered' => ! $published,
                                    'newWhoCanCome' => $newWhoCanCome ?? null, 'itemRows' => $itemRows ?? null, 'itemsWhyOff' => $itemsWhyOff ?? null, 'currency' => $currency ?? '', 'fromLabel' => $fromLabel,
                                ])
                                @if ($ownWhyOff !== null)
                                    <div class="form-hint mb-3" data-testid="eventNoPermission">{{ $ownWhyOff }}</div>
                                @endif
                            </fieldset>
                        </x-card>
                        <x-slot:side>
                            @if ($new)
                                {{-- Drawn again in place for the program picked (the combobox's redraws); empty, it draws no side. --}}
                                <div id="{{ ShowSession::PROGRAM_FACTS }}" data-mh-part>
                                    @if ($program !== null)
                                        @include('admin.sessions.programFacts', ['program' => $program, 'session' => $session, 'programTaxClasses' => $programTaxClasses ?? null])
                                    @endif
                                </div>
                            @elseif ($program !== null)
                                @include('admin.sessions.programFacts', ['program' => $program, 'session' => $session, 'programTaxClasses' => $programTaxClasses ?? null])
                            @endif
                            @unless ($new)
                            <x-card title="About" id="eventAboutTitle" testid="about" :level="3">
                                <dl class="row mb-0 text-secondary">
                                    <dt class="col-5">Type</dt><dd class="col-7" data-testid="aboutType">{{ SessionWords::type($session) }}</dd>
                                    <dt class="col-5">Created</dt><dd class="col-7"><x-moment :at="$session->createdAt" /></dd>
                                    <dt class="col-5">Published</dt><dd class="col-7 mb-0" data-testid="aboutPublished">@if ($session->publishedAt !== null)<x-moment :at="$session->publishedAt" />@else Not published @endif</dd>
                                </dl>
                            </x-card>
                            @endunless
                        </x-slot:side>
                    </x-record-section>

                    <x-record-section id="eventDateSection" title="Date and place" testid="sectionDate">
                        <x-card title="Date and time" id="eventTimesTitle" testid="dateCard" :level="3">
                            @include('admin.sessions.dateAndPlace', ['parts' => ['times'], 'session' => $session, 'form' => $form, 'faults' => $faults, 'timesOpen' => $timesOpen, 'timesSaved' => $timesSaved, 'areas' => $areas, 'ownWhyOff' => $ownWhyOff, 'closed' => $canceled, 'typedStart' => $typedStart ?? null, 'firstAreas' => $firstAreas ?? []])
                        </x-card>
                        <x-slot:side>
                            <x-card title="Location" id="eventPlaceTitle" testid="place" :level="3">
                                @include('admin.sessions.dateAndPlace', ['parts' => ['place'], 'session' => $session, 'form' => $form, 'faults' => $faults, 'timesOpen' => $timesOpen, 'timesSaved' => $timesSaved, 'areas' => $areas, 'ownWhyOff' => $ownWhyOff, 'closed' => $canceled, 'values' => $values, 'leftLabel' => $from !== null ? 'As in the session it starts from' : 'Not yet'])
                            </x-card>
                        </x-slot:side>
                    </x-record-section>

                    <x-record-section id="eventRegistrationSection" title="Registration and cancellation" testid="sectionRegistration">
                        <x-card title="Registration" id="eventRegistrationTitle" testid="registrationCard" :level="3">
                            <fieldset @disabled($ownWhyOff !== null || $canceled) data-testid="eventPriceFields">
                                @include('admin.sessions.registrationAndPrices', ['parts' => ['registration', 'sessionTerms', 'guests'], 'form' => $form, 'faults' => $faults, 'now' => $now, 'values' => $values, 'fromLabel' => $fromLabel, 'terms' => $termsDrawn,
                                    'newPage' => $new, 'termsNoPermission' => $ownWhyOff !== null])
                            </fieldset>
                        </x-card>
                        @unless ($new)
                        <x-slot:side>
                            <x-card title="Seats" id="eventSeatsTitle" part="eventSeats" testid="seatsCard" :level="3">
                                <p class="mb-0" data-testid="seats">{{ SessionWords::seats($session) }}</p>
                            </x-card>
                            <x-card title="What it asks" id="eventAsksTitle" testid="asks" :level="3">
                                @if (($session->asks ?? []) !== [])
                                    <ul class="mb-0">
                                        @foreach ($session->asks ?? [] as $ask)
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

                    @if ($accessChoices !== null)
                        <x-record-section id="eventAccessSection" title="Access" card testid="sectionAccess">
                            @include('admin.sessions.access', ['access' => $accessNow, 'form' => $form, 'accessChoices' => $accessChoices, 'accessWhyOff' => $ownWhyOff, 'closed' => $canceled, 'registrationNow' => $now('registration')])
                        </x-record-section>
                    @endif

                    @if ($payShown)
                        <x-record-section id="eventPaySection" title="Instructor pay" card testid="sectionPay">
                            @if ($pay !== null)
                                @include('admin.sessions.instructorPay', ['form' => $form, 'pay' => $pay, 'runRanges' => $runRanges, 'rangeNow' => $rangeNow, 'otherRange' => $otherRange])
                            @else
                                @include('admin.instructorPay.card', ['pay' => $payCard, 'bare' => true])
                            @endif
                        </x-record-section>
                    @endif

                    @if (isset($sections['eventLinksSection']))
                    <x-record-section id="eventLinksSection" title="Links and posting" testid="sectionLinks">
                        <x-card title="Links" id="eventLinksTitle" testid="linksCard" :level="3">
                            @if (! $new || $knownProgram !== null)
                                @php($programDocuments = $new ? $knownProgram->documents : $session->documents ?? [])
                                @php($programLinks = $new ? $knownProgram->links ?? [] : $session->programLinks ?? [])
                                @php($programOfIt = $new ? $knownProgram->id : $session->program?->id)
                                <div class="mb-3" data-testid="eventDocuments">
                                    <span class="form-label d-block">From its program</span>
                                    @if ($programDocuments === [] && $programLinks === [])
                                        <p class="text-secondary mb-0">None.</p>
                                    @else
                                        @include('portal.documents.carried', ['documents' => $programDocuments, 'programLinks' => $programLinks, 'links' => [], 'layout' => 'lines', 'testid' => 'eventDocumentList'])
                                    @endif
                                    @if ($programLinks !== [] && $programOfIt !== null)
                                        <p class="form-hint mt-1 mb-0" data-testid="eventProgramLinksSetOn">Its links are set on <a href="{{ route('admin.programs.show', ['programId' => $programOfIt]) }}" data-testid="eventProgramLinksProgram">the program</a>.</p>
                                    @endif
                                </div>
                            @endif
                            @if ($links !== null)
                                @include('admin.sessions.linksAndPosting', ['parts' => ['links'], 'form' => $form, 'faults' => $faults, 'links' => $links, 'linksWhyOff' => $linksOff, 'closed' => $canceled])
                            @endif
                        </x-card>
                        @if (! $new || $listingChoices !== null)
                        <x-slot:side>
                            <x-card title="Where it is posted" id="eventPostingTitle" testid="postingCard" :level="3">
                                <fieldset @disabled($ownWhyOff !== null || $canceled) data-testid="eventOwnFieldsAfter">
                                    @include('admin.sessions.linksAndPosting', ['parts' => ['posting'], 'form' => $form, 'faults' => $faults, 'links' => null, 'linksWhyOff' => null, 'typedKept' => $typedKept, 'runRanges' => $runRanges, 'rangeNow' => $rangeNow, 'listingChoices' => $listingChoices,
                                        'drawn' => ! $new])
                                </fieldset>
                                @unless ($new)
                                    @include('admin.sessions.listings.card')
                                @endunless
                            </x-card>
                        </x-slot:side>
                        @endif
                    </x-record-section>
                    @endif

                    @if ($new)
                        {{-- Who teaches it, named on the form and set once it is made; the other cards of People are of a session that exists. --}}
                        <x-record-section id="eventPeopleSection" title="People" testid="sectionPeople">
                            {{-- Drawn again in place for the program picked (the combobox's redraws), so the pills search its list. --}}
                            <div id="{{ ShowSession::INSTRUCTOR_PICKS }}" data-mh-part>
                            <x-card title="Instructors" id="eventInstructorsTitle" testid="instructors" :level="3">
                                <fieldset @disabled($ownWhyOff !== null) data-testid="eventInstructorFields">
                                    @if ($instructorsProgram !== null)
                                        <x-pills-field :form="$form" :faults="$faults" :field="CreateSession::INSTRUCTORS" :name="CreateSession::INSTRUCTORS" label="Instructors" :search="route('admin.picks.programInstructors', [\App\Support\Kit\Pills::WITHIN => $instructorsProgram])" add-label="+ Add an instructor"
                                                       :no-permission="$instructorsWhyOff !== null" hint="Who teaches it, among the program's instructors." testid="eventInstructorPicks" />
                                    @else
                                        <x-pills-field :form="$form" :faults="$faults" :field="CreateSession::INSTRUCTORS" :name="CreateSession::INSTRUCTORS" label="Instructors" :search="route('admin.picks.people')" add-label="+ Add an instructor"
                                                       :no-permission="$instructorsWhyOff !== null" :hint="$knownProgram !== null ? 'Who hosts it, from the whole roll.' : 'Who teaches it: for a class, among the program\'s instructors; for an event, its hosts from the whole roll.'" testid="eventInstructorPicks" />
                                        @if ($knownProgram === null)
                                            <noscript>
                                                <x-button small :name="CreateSession::SHOW_PROGRAM" value="1" formnovalidate testid="showProgramInstructors">Show the program's instructors</x-button>
                                            </noscript>
                                        @endif
                                    @endif
                                </fieldset>
                            </x-card>
                            </div>
                        </x-record-section>
                    @endif
                </fieldset>
            </form>
        </div>

        @unless ($new)
        <div id="eventPeople" data-mh-part>
            <x-record-section id="eventPeopleSection" title="People" testid="sectionPeople">
                @include('admin.sessions.instructors')
                @include('admin.sessions.registrations')
                @if ($accessLog !== null)
                    @include('admin.sessions.accessLog')
                @endif
                @include('admin.sessions.waitlist')
                @include('admin.sessions.holds')
                @include('hardware.tablet.card', ['tablets' => $tablets])
            </x-record-section>
        </div>
        @include('admin.sessions.glance')
        @endunless
    </div>
</x-layouts.admin>
