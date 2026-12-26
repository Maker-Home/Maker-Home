{{--
    A session's page, which is its form in the sections Session and From the program, with the section
    Registrations after it, and New session's second step with Create or Book the area where Save stands, drawn
    by this one view (ADM-1, EVT-1, EVT-8, EVT-15, W-39, W-54). $session is the session as read, or null
    on New session's second step, for $program, the program known as it is drawn, as New session, Duplicate
    ($from) or Book an area ($hold); $steps the way back and the stepping; $saveWhyOff why Save is drawn
    disabled, where no group is open to the person or the session is canceled; $etag the version tag and
    $othersSaved the line of what was saved; $actions the acts More offers for the session's state, Publish
    behind its box, Duplicate and Cancel the session, with $publishKey and $cancelKey their idempotency keys;
    $repeatKey the key the repeat is sent with; $notices what stands under the head in a part of its own,
    Canceled with its reason, Moved, an instructor's request that waits, "It has ended." and a new program's
    picture not saved; $open which groups are open, a group drawn disabled with the kit's sentence being not
    sent, every group on a canceled session; $moveOpen whether the person may move the session, a published
    session's times, areas and location being drawn disabled with the kit's sentence where they may not; $linksOff and $linksWhyOff why the links are drawn disabled;
    $instructorsRedrawForm whether Who teaches it redraws the form too, since it draws Instructor pay;
    $instructorsProgram and $instructorsWhyOff a new session's instructors and why they cannot be chosen;
    $newAccess what a new session's Access starts with; $accessLog who came in on its passes. For a session of a
    run one Save stands for each choice of Which sessions, carrying the count the read answered and shown while
    its choice is chosen. The head is marked to renew, so a card's press takes the session's new tag into the
    open form. Most of a session is its program's, so From the program holds three cards each behind a switch,
    Registration and cancellation, Access and Instructor pay, on where the session's equals the program's; Who
    teaches it acts in place by forms drawn after the form; Registrations holds the card Seats, which every
    press that changes the count redraws, who is registered, who is waiting, the seats held and the check-in
    tablets. New session's lines under the head say what is the program's, what is set here and that it is
    created as a draft, and its form carries the program as a hidden field.
--}}
@use('App\ApiClient\Program')
@use('App\ApiClient\SessionRange')
@use('App\ApiClient\SessionRegistration')
@use('App\ApiClient\SessionState')
@use('App\ApiClient\RefusalCode')
@use('App\Http\Controllers\Admin\Sessions\ChangeSession')
@use('App\Http\Controllers\Admin\Sessions\CreateSession')
@use('App\Http\Controllers\Admin\Sessions\SessionInput')
@use('App\Http\Controllers\Admin\Sessions\ShowSession')
@use('App\Support\Admin\Sessions\SessionAccessFields')
@use('App\Support\Admin\Sessions\SessionDetailsDrawn')
@use('App\Support\Admin\Sessions\SessionWords')
@use('App\Support\Admin\Sessions\TermsForm')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\RecordTags')
@use('App\Support\Sessions\ChangeRequestWords')
@use('App\Support\Kit\NoPermission')
@inject('organization', 'App\Services\Admin\OrganizationTime')
@inject('clock', 'Psr\Clock\ClockInterface')
@php
    $new = $session === null;
    $form = $new ? CreateSession::FORM : ChangeSession::FORM;
    $refusal = $faults->refusalFor($form);
    $doubleBooked = $refusal?->knownCode() === RefusalCode::AreaClash;
    $currency = $organization->organization()?->currency;
    $saves = [];
    $knownProgram = $program instanceof Program ? $program : null;
    if ($new) {
        // New session's second step: New session, Duplicate ($from) or Book an area ($hold), for a program known as it is drawn.
        $here = null;
        $runRanges = null;
        $canceled = false;
        $published = false;
        $isClass = $knownProgram !== null && $knownProgram->type !== \App\ApiClient\ProgramType::Event;
        $registers = $knownProgram === null || $knownProgram->registration === SessionRegistration::Here;
        $title = $from !== null ? 'Duplicate the session' : ($hold ? 'Book an area' : 'New session');
        $values = $from !== null ? [] : [
            'private' => $hold ? '1' : '0',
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
        $typedStart = $faults->form === $form && is_string(old('startsAt')) ? \App\Support\Admin\Sessions\RepeatStart::typed(old('startsAt'), $organization->zone()) : null;
        $ownWhyOff = $saveWhyOff;
        // A new session starts with its program's terms, each null for the organization's setting (EVT-1, EVT-7).
        $termsDrawn = ['closes' => \App\Support\Kit\TimeBefore::hoursOf($knownProgram?->registrationClosesSecondsBefore), 'cancel' => \App\Support\Kit\TimeBefore::hoursOf($knownProgram?->cancelSecondsBefore), 'refund' => $knownProgram?->cancellationFeePercent];
        $termsInForce = \App\Support\Admin\Sessions\TermsInForce::of($knownProgram?->effectiveTerms);
        $termsFollow = true;
        $accessFollows = true;
        $sections = [
            'eventSessionSection' => 'Session',
            'eventProgramSection' => 'From the program',
        ];
        $linksOff = $linksWhyOff;
        $accessNow = $newAccess;
        $payShown = false;
    } else {
        $from = null;
        $hold = false;
        $title = SessionWords::title($session, $organization->zone());
        $here = route('admin.sessions.show', ['sessionId' => $session->id, ...$fromList]);
        $runRanges = $session->ranges !== null && $session->ranges->thisAndFollowing !== null ? $session->ranges : null;
        $canceled = $session->state === SessionState::Canceled;
        $isClass = $session->type !== \App\ApiClient\ProgramType::Event;
        $registers = $session->registration !== SessionRegistration::None;
        $published = $session->publishedAt !== null;
        $publishRefusal = $faults->refusalFor(ShowSession::PUBLISH_FORM);
        $cancelRefusal = $faults->refusalFor(ShowSession::CANCEL_FORM);
        // The session's terms follow the program's where its three equal the program's as they stand now (EVT-1, EVT-7).
        $termsFollow = $knownProgram !== null && $session->registrationClosesSecondsBefore === $knownProgram->registrationClosesSecondsBefore
            && $session->cancelSecondsBefore === $knownProgram->cancelSecondsBefore && $session->cancellationFeePercent === $knownProgram->cancellationFeePercent;
        // Its access follows the program's where the two are the same arrangement (EVT-34).
        $accessFollows = $knownProgram !== null && $knownProgram->access !== null && $session->access !== null
            && SessionAccessFields::signature(SessionAccessFields::ofAnswer($session->access)) === SessionAccessFields::signature(SessionAccessFields::ofAnswer($knownProgram->access));
        $values = [
            'private' => $session->private ? '1' : '0',
            'guestLimit' => (string) ($session->guestLimit ?? 0),
            'waitlistMode' => $session->waitlistMode instanceof \BackedEnum ? $session->waitlistMode->value : (string) ($session->waitlistMode ?? ''),
            // When a seat frees follows the organization's way only where the read says so (EVT-31).
            SessionInput::WAITLIST_FOLLOWS => $session->waitlistModeOwn === false ? '1' : '0',
            'note' => $session->note ?? '',
            SessionInput::TERMS_FOLLOW => $termsFollow ? '1' : '0',
            SessionInput::ACCESS_FOLLOWS => $accessFollows ? '1' : '0',
            SessionInput::PROGRAM => $session->program?->id ?? '',
        ];
        $termsDrawn = ['closes' => \App\Support\Kit\TimeBefore::hoursOf($session->registrationClosesSecondsBefore), 'cancel' => \App\Support\Kit\TimeBefore::hoursOf($session->cancelSecondsBefore), 'refund' => $session->cancellationFeePercent];
        $termsInForce = \App\Support\Admin\Sessions\TermsInForce::of($session->effectiveTerms);
        $values += TermsForm::drawn($termsDrawn['closes'], $termsDrawn['cancel'], $termsDrawn['refund'], $termsInForce, $termsFollow);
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
        $sections = [
            'eventSessionSection' => 'Session',
            'eventProgramSection' => 'From the program',
            'eventRegistrationsSection' => 'Registrations',
        ];
        foreach ($runRanges === null ? [] : [SessionRange::ThisAndFollowing->value => $runRanges->thisAndFollowing, SessionRange::AllSessions->value => $runRanges->allSessions] as $range => $rangeCount) {
            if ($rangeCount !== null && $rangeCount->sessions > 0) {
                $saves[] = ['name' => SessionInput::SAVE_RANGE, 'value' => $range, 'words' => 'Save '.($rangeCount->sessions === 1 ? '1 session' : $rangeCount->sessions.' sessions'), 'shownWhen' => 'range:'.$range, 'testid' => 'saveRange-'.$range];
            }
        }
    }
    // The program's terms in force, in words, as they stand now (EVT-7).
    $programTermsWords = $knownProgram === null ? null : SessionWords::termsLine(\App\Support\Kit\TimeBefore::hoursOf($knownProgram->effectiveTerms->registrationClosesSecondsBefore), \App\Support\Kit\TimeBefore::hoursOf($knownProgram->effectiveTerms->cancelSecondsBefore), $knownProgram->effectiveTerms->cancellationFeePercent);
    // What the sections share (App\Support\Admin\Sessions\SessionDetailsDrawn).
    $now = SessionDetailsDrawn::now(request(), $faults, $form, $typedKept, $values);
    // The choice of which sessions of a run the form, and the box that cancels, are drawn with.
    $rangeNow = $runRanges === null ? null : SessionDetailsDrawn::rangeChosen(request(), $runRanges, $faults, $form, ! $canceled);
    $cancelRangeNow = $runRanges === null ? null : SessionDetailsDrawn::rangeChosen(request(), $runRanges, $faults, ShowSession::CANCEL_FORM);
    $fault = static fn (string $field): ?string => $faults->fieldFor($form, $field);
    $programName = $knownProgram?->name ?? $session?->program?->name;
    $programId = $knownProgram?->id ?? $session?->program?->id;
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
    @if ($new)
        <x-record-head :title="$title" :steps="$steps" :sections="$sections" part="eventHead" :form="ShowSession::FORM_ID" :save="$hold ? 'Book the area' : 'Create'" :save-why-off="$saveWhyOff" :changed="$faults->form === $form">
            @if ($programName !== null && $programId !== null)
                <x-slot:line>
                    <span class="text-secondary small" data-testid="newSessionOf">of <a href="{{ route('admin.programs.show', ['programId' => $programId]) }}" data-testid="newSessionProgram">{{ $programName }}</a></span>
                </x-slot:line>
            @endif
        </x-record-head>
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
            @if ($session->program !== null)
                <span class="text-secondary small" data-testid="sessionOf">of <a href="{{ route('admin.programs.show', ['programId' => $session->program->id]) }}" data-testid="sessionProgram">{{ $session->program->name }}</a></span>
            @endif
        </x-slot:line>
        <x-slot:facts>
            <span data-testid="sessionWhen">{{ SessionWords::when($session, $organization->zone(), $clock->now()) }}</span>
            <span data-testid="sessionPlace">{{ SessionWords::place($session->place) }}</span>
        </x-slot:facts>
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
            <div class="mh-record__line" data-testid="newEventLine">
                @if ($from !== null)
                    <p class="text-secondary mb-1">Starting from {{ SessionWords::title($from, $organization->zone()) }}: what you leave empty is taken from it, all but its date and time.</p>
                @elseif ($hold)
                    <p class="text-secondary mb-1">A private use of an area. It books the area, and only admins see it.</p>
                @else
                    <p class="text-secondary mb-1" data-testid="newSessionOwn">What people read about it, who can come, how people register, prices and seats are the program's, the same for every session of it. Here you set when and where this session runs, who teaches it, and anything it has to say of its own.</p>
                @endif
                <p class="text-secondary small mb-0" data-testid="newSessionDraft">It is created as a draft, which nobody else sees until it is published.</p>
            </div>
            @if ($pictureNotSaved !== null)
                <x-alert tone="danger" data-testid="pictureNotSaved">{{ $pictureNotSaved }}</x-alert>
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
                    <input type="hidden" name="programId" value="{{ $programId }}">
                    @if ($backToPick)
                        <input type="hidden" name="{{ CreateSession::PICKED }}" value="1">
                    @endif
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
                @if ($refusal !== null && ! $doubleBooked)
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
                    <x-record-section id="eventSessionSection" title="Session" testid="sectionSession">
                        @unless ($new)
                            @foreach ($values as $field => $value)
                                <input type="hidden" name="{{ SessionInput::DRAWN }}{{ collect(explode('.', $field))->map(fn (string $part): string => '['.$part.']')->implode('') }}" value="{{ $value }}">
                            @endforeach
                        @endunless
                        @php
                            // A published session's times, areas and location go by its move, which asks a permission of its own (EVT-8).
                            $whereWhyOff = $ownWhyOff ?? (! $new && $session->state === SessionState::Published && ! $moveOpen ? NoPermission::WORDS : null);
                        @endphp
                        <x-card title="When and where" id="eventWhenTitle" testid="whenAndWhere" :level="3">
                            @include('admin.sessions.dateAndPlace', ['parts' => ['times'], 'session' => $session, 'form' => $form, 'faults' => $faults, 'timesOpen' => $timesOpen, 'timesSaved' => $timesSaved, 'areas' => $areas, 'ownWhyOff' => $whereWhyOff, 'closed' => $canceled, 'typedStart' => $typedStart ?? null, 'firstAreas' => $firstAreas ?? []])
                            @include('admin.sessions.dateAndPlace', ['parts' => ['place'], 'session' => $session, 'form' => $form, 'faults' => $faults, 'timesOpen' => $timesOpen, 'timesSaved' => $timesSaved, 'areas' => $areas, 'ownWhyOff' => $whereWhyOff, 'closed' => $canceled, 'values' => $values, 'leftLabel' => $from !== null ? 'As in the session it starts from' : 'Not yet'])
                        </x-card>
                        @if ($new)
                            <x-card title="Who teaches it" id="eventInstructorsTitle" testid="instructors" :level="3">
                                <fieldset @disabled($ownWhyOff !== null) data-testid="eventInstructorFields">
                                    @if ($instructorsProgram !== null)
                                        <x-pills-field :form="$form" :faults="$faults" :field="CreateSession::INSTRUCTORS" :name="CreateSession::INSTRUCTORS" label="Instructors" :search="route('admin.picks.programInstructors', [\App\Support\Kit\Pills::WITHIN => $instructorsProgram])" add-label="+ Add an instructor"
                                                       :no-permission="$instructorsWhyOff !== null" hint="Among the program's instructors. A session of a class is not published without one." testid="eventInstructorPicks" />
                                    @else
                                        <x-pills-field :form="$form" :faults="$faults" :field="CreateSession::INSTRUCTORS" :name="CreateSession::INSTRUCTORS" label="Instructors" :search="route('admin.picks.people')" add-label="+ Add an instructor"
                                                       :no-permission="$instructorsWhyOff !== null" hint="Who hosts it, from the whole roll." testid="eventInstructorPicks" />
                                    @endif
                                </fieldset>
                            </x-card>
                        @else
                            @include('admin.sessions.instructors')
                        @endif
                        <x-card title="What this session says of its own" id="eventOwnTitle" testid="description" :level="3">
                            {{-- Note, then the session's own links under their own permission, then Private: the links stand outside the two groups of the card's own fields, so each is open as its own permission says. --}}
                            <fieldset @disabled($ownWhyOff !== null || $canceled) data-testid="eventOwnFields">
                                @include('admin.sessions.facts', [
                                    'parts' => ['note'],
                                    'form' => $form, 'faults' => $faults, 'values' => $values, 'now' => $now, 'session' => $session, 'privateOffered' => ! $published,
                                ])
                            </fieldset>
                            @if ($links !== null)
                                @include('admin.sessions.linksAndPosting', ['parts' => ['links'], 'form' => $form, 'faults' => $faults, 'links' => $links, 'linksWhyOff' => $linksOff, 'closed' => $canceled])
                            @endif
                            @unless ($published)
                                <fieldset @disabled($ownWhyOff !== null || $canceled) data-testid="eventOwnFieldsPrivate">
                                    @include('admin.sessions.facts', [
                                        'parts' => ['private'],
                                        'form' => $form, 'faults' => $faults, 'values' => $values, 'now' => $now, 'session' => $session, 'privateOffered' => true,
                                    ])
                                </fieldset>
                            @endunless
                            @if ($ownWhyOff !== null)
                                <div class="form-hint mb-3" data-testid="eventNoPermission">{{ $ownWhyOff }}</div>
                            @endif
                        </x-card>
                        <x-slot:side>
                            @if ($program !== null)
                                @include('admin.sessions.programFacts', ['program' => $program, 'session' => $session, 'programTaxClasses' => $programTaxClasses ?? null])
                            @endif
                            @if (! $new || $listingChoices !== null)
                                <x-card title="Where it is posted" id="eventPostingTitle" testid="postingCard" :level="3">
                                    <fieldset @disabled($ownWhyOff !== null || $canceled) data-testid="eventOwnFieldsAfter">
                                        @include('admin.sessions.linksAndPosting', ['parts' => ['posting'], 'form' => $form, 'faults' => $faults, 'links' => null, 'linksWhyOff' => null, 'typedKept' => $typedKept, 'runRanges' => $runRanges, 'rangeNow' => $rangeNow, 'listingChoices' => $listingChoices,
                                            'drawn' => ! $new])
                                    </fieldset>
                                    @unless ($new)
                                        @include('admin.sessions.listings.card')
                                    @endunless
                                </x-card>
                            @endif
                        </x-slot:side>
                    </x-record-section>

                    <x-record-section id="eventProgramSection" title="From the program" testid="sectionProgram">
                        <p class="text-secondary" data-testid="fromProgramLine">
                            @if ($new)
                                Every session of the program starts with these. A session rarely needs its own. Switch one off to set this session's own; after Create, a change to the program does not reach this session.
                            @else
                                This session took these from the program when it was made. A change to the program does not reach it; what is switched to this session's own is edited here.
                            @endif
                        </p>
                        <x-card title="Registration and cancellation" id="eventRegistrationTitle" testid="registrationCard" :level="3">
                            @if ($registers)
                                <fieldset @disabled($ownWhyOff !== null || $canceled) data-testid="eventPriceFields">
                                    @include('admin.sessions.registrationAndPrices', ['parts' => ['sessionTerms', 'guests'], 'form' => $form, 'faults' => $faults, 'now' => $now, 'values' => $values, 'fromLabel' => $fromLabel, 'terms' => $termsDrawn,
                                        'newPage' => $new, 'termsNoPermission' => $ownWhyOff !== null, 'termsFollow' => $termsFollow, 'programTermsWords' => $programTermsWords, 'termsInForce' => $termsInForce])
                                </fieldset>
                            @else
                                <p class="mb-0" data-testid="nobodyRegisters">Nobody registers for a session of this program: people just come, and it is free. It is set on the program.</p>
                            @endif
                        </x-card>
                        @if ($accessChoices !== null && $registers)
                            <x-card title="Access" id="eventAccessTitle" testid="sectionAccess" :level="3">
                                @include('admin.sessions.access', ['access' => $accessNow, 'form' => $form, 'accessChoices' => $accessChoices, 'accessWhyOff' => $ownWhyOff, 'closed' => $canceled, 'accessFollows' => $accessFollows, 'programAccess' => $knownProgram?->access, 'newPage' => $new])
                            </x-card>
                        @endif
                        @if ($payShown)
                            <x-card title="Instructor pay" id="eventPayTitle" testid="sectionPay" :level="3">
                                @if ($pay !== null)
                                    @include('admin.sessions.instructorPay', ['form' => $form, 'pay' => $pay, 'runRanges' => $runRanges, 'rangeNow' => $rangeNow, 'otherRange' => $otherRange])
                                @else
                                    @include('admin.instructorPay.card', ['pay' => $payCard, 'bare' => true])
                                @endif
                            </x-card>
                        @endif
                    </x-record-section>
                </fieldset>
            </form>
        </div>

        @unless ($new)
        {{-- The forms of the instructors' Remove, whose buttons stand in the form above and send these by their form attribute. --}}
        @include('admin.sessions.instructorForms')
        <div id="eventPeople" data-mh-part>
            <x-record-section id="eventRegistrationsSection" title="Registrations" testid="sectionRegistrations">
                <x-card title="Seats" id="eventSeatsTitle" part="eventSeats" testid="seatsCard" :level="3">
                    <p class="mb-0" data-testid="seatsTaken">{{ SessionWords::seatsTaken($session) }}</p>
                </x-card>
                @include('admin.sessions.registrations')
                @if ($accessLog !== null)
                    @include('admin.sessions.accessLog')
                @endif
                @include('admin.sessions.waitlist')
                @include('admin.sessions.holds')
                @include('hardware.tablet.card', ['tablets' => $tablets])
            </x-record-section>
        </div>
        @endunless
    </div>
</x-layouts.admin>
