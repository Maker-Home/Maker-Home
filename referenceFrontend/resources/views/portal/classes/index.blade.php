{{--
    The page of classes (App\Http\Controllers\Portal\Classes\ShowClasses, EVT-17, POR-8, POR-12).

    The courses, in two columns (<x-split>). The main one: a card for each course ($cards,
    App\Support\Portal\CourseCard), each one link to the course's page, opened in the modal. On the left the
    mark, the name and who can come as small plain marks; on the right the one line with its dot and the one
    button, which is part of the link, so the card has one place to press. With none, "No classes to show".
    The kit's event card (<x-calendar.event>) is not used: it draws a line of when and where from a start
    and an end, which a course does not have, so the card is drawn with the kit's plain parts. The side:
    "You're interested in" ($requests), each open request by its course's name or the name typed, with the
    days and times in one line, Message the steward on a suggestion that names an area ($request['message'],
    drawn disabled with its words where the area has no steward yet)
    and Not interested behind the kit's "are you sure", or "Nothing yet";
    "Suggest a class", with the soft button that opens its form ($suggest) in the modal; and "Your
    applications" ($applications, portal.teaching.applications) where it is not null. The side stands on
    top on a narrow screen. A refusal of a list ($coursesRefused, $requestsRefused) is drawn in its place,
    and of Not interested in its card, in the server's words. What the last form did is drawn at the top.

    Teaching. For an instructor ($teacher) it stands first, under the heading "Teaching": "Classes you
    teach" ($classes, App\Support\Portal\TaughtClass), each one link to its roster, with when and where and
    how many are registered and checked in, today's first, and the mark of a request to move or cancel it
    that waits. A class closed to its instructors with its attendance not submitted ($class->closed) is
    drawn with the line that says so, and its roster drawn disabled, never followed. With none, "No classes
    to teach". A refusal of the list ($classesRefused) is shown in its place. The practice class
    ($practice, its card's address, POR-21) is its first row, in the primary color, and the only one where
    the person teaches nothing, so the empty state is then not drawn; public/assets/portal/practice.js moves
    it to the foot of the list and dims it once the browser keeps that it was done, which it writes where
    the page says practice attendance was just submitted ($practiceDone, marked data-mh-practice-done).
    Under it, "Courses you teach" ($taught, portal.teaching.coursesYouTeach), with the person's open offers
    to teach under their courses, drawn only where it is not null. Then, under the
    heading "Courses", the two columns, and "Courses that need teachers" ($needed,
    portal.teaching.coursesNeedTeachers) at the foot. For a person who is not an instructor the two columns
    come first, with no heading, then the heading "Teaching": the organization's words about teaching
    ($about, its lines) in a plain card with no title, as plain text with each line break kept, not drawn
    while there are none, and "Courses that need teachers".

    The head: Your pay ($pay, INS-7), a link to a page of its own, for an instructor; Schedule a class
    ($schedule), which opens its form in a modal, for a person who may schedule one, whose save goes on to
    the new class's roster, a page of its own (data-mh-page); and Interested in teaching a course, which
    opens its form in the modal, for every person whose own record can be read ($needed not null); the page
    loads public/assets/formFits.js, which shows that form's dates only while a course the person offers to
    teach is chosen.

    Every press acts in place (public/assets/parts.js). Not interested, a course's page and Suggest a class,
    each opened in the modal, redraw the two lists, the parts ShowClasses::LISTS. Each press and form of
    teaching redraws the parts ShowClasses::BOARD: #teachingBoard, the instructor's card with a refusal
    of Withdraw or of Pause my teaching or Resume my teaching ($pressRefused) over it; #teachingNeeded, "Courses that need teachers";
    and #teachingApplications, "Your applications" with a refusal of its Withdraw ($applicationRefused)
    over it. Each is drawn, if empty, wherever the page is drawn, so that every press finds the three.
--}}
@inject('toursTaken', 'App\Services\Tours\ToursTaken')
@use('App\Http\Controllers\Portal\Classes\ShowClasses')
@use('App\Http\Controllers\Portal\Classes\WithdrawClassRequest')
@use('App\Http\Controllers\Portal\Teaching\ShowApplyToTeach')
@use('App\Services\Portal\PracticeClass')
<x-layouts.portal :title="ShowClasses::TITLE">
    <x-slot:scripts>
        @if ($practice !== null)
            <script src="/assets/portal/practice.js?v={{ (int) filemtime(public_path('assets/portal/practice.js')) }}" defer></script>
        @endif
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header :title="ShowClasses::TITLE">
        <x-slot:actions>
            @if ($pay !== null)
                <x-button :href="$pay" testid="yourPay">Your pay</x-button>
            @endif
            @if ($schedule !== null)
                <x-button variant="primary" :href="$schedule" modal testid="scheduleClass" data-mh-page>Schedule a class</x-button>
            @endif
            @if ($needed !== null)
                <x-button :variant="$schedule === null ? 'primary' : 'secondary'" :href="route('portal.teaching.applications.new')" modal :target="\App\Http\Controllers\Portal\Classes\ShowClasses::BOARD" testid="interestedInTeaching">{{ ShowApplyToTeach::TITLE }}</x-button>
            @endif
        </x-slot:actions>
    </x-page-header>
    @if ($practiceDone !== null)
        <x-alert tone="success" data-testid="practiceDone" data-mh-practice-done>{{ $practiceDone }}</x-alert>
    @endif

    @if ($teacher)
        <h2 class="h3 mb-3" id="teachingHeading" data-testid="teachingHeading">Teaching</h2>
        <div class="d-grid gap-3 mb-4">
            <x-card title="Classes you teach" id="teachingTitle" testid="teachingClasses" level="3" flush>
                @if ($classesRefused !== null)
                    <div class="card-body"><x-refusal :refusal="$classesRefused" /></div>
                @elseif ($classes === [] && $practice === null)
                    <div class="card-body"><x-empty icon="calendar-event" testid="nothingToTeach">No classes to teach</x-empty></div>
                @else
                    <div class="list-group list-group-flush" data-mh-practice-list>
                        @if ($practice !== null)
                            <a class="list-group-item list-group-item-action" href="{{ $practice }}" data-testid="practiceClass" data-mh-practice data-mh-practice-taken="{{ ($practiceTaken = $toursTaken->practiceDone()) === null ? 'unknown' : ($practiceTaken ? 'true' : 'false') }}">
                                <span class="d-block fw-bold text-primary">{{ PracticeClass::TITLE }}</span>
                                <span class="badge bg-primary text-primary-fg">Practice</span>
                                <span class="d-block text-secondary">Made-up people.</span>
                            </a>
                        @endif
                        @foreach ($classes as $class)
                            @if ($class->closed !== null)
                                <div class="list-group-item" data-testid="teachingClassClosed">
                                    <span class="d-block fw-bold">{{ $class->title }}</span>
                                    <span class="d-block text-secondary">{{ $class->whenAndWhere() }}</span>
                                    <span class="d-block mb-2" data-testid="teachingClosed">{{ $class->closed }}</span>
                                    <span class="btn btn-sm disabled" role="link" aria-disabled="true" data-testid="teachingRosterDisabled">Roster<span class="visually-hidden">, closed</span></span>
                                </div>
                            @else
                                <a class="list-group-item list-group-item-action" href="{{ $class->href }}" data-testid="teachingClass">
                                    <span class="d-block fw-bold">{{ $class->title }}</span>
                                    @if ($class->requested !== null)
                                        <x-status tone="warning" data-testid="changeRequested">{{ $class->requested }}</x-status>
                                    @endif
                                    <span class="d-block text-secondary">{{ $class->whenAndWhere() }}</span>
                                    @if ($class->counts !== null)
                                        <span class="d-block" data-testid="teachingCounts">{{ $class->counts }}</span>
                                    @endif
                                </a>
                            @endif
                        @endforeach
                    </div>
                @endif
            </x-card>
            @include('portal.classes.teachingBoard')
        </div>
        <h2 class="h3 mb-3" id="coursesHeading" data-testid="coursesHeading">Courses</h2>
    @endif

    <x-split>
        <x-slot:side>
            <div class="d-grid gap-3">
                <x-card plain title="You're interested in" id="classRequestsTitle" part="classRequests" testid="classRequests">
                    @if ($faults->refusalFor(WithdrawClassRequest::FORM) !== null)
                        <x-refusal :refusal="$faults->refusalFor(WithdrawClassRequest::FORM)" />
                    @endif
                    @if ($requestsRefused !== null)
                        <x-refusal :refusal="$requestsRefused" />
                    @elseif ($requests === [])
                        <p class="mb-0" data-testid="noClassRequests">Nothing yet</p>
                    @else
                        <ul class="list-unstyled d-grid gap-3 mb-0">
                            @foreach ($requests as $request)
                                <li data-testid="classRequest">
                                    <span class="d-block fw-bold">{{ $request['name'] }}</span>
                                    <span class="d-block text-secondary mb-2" data-testid="classRequestWhen">{{ $request['when'] }}</span>
                                    @if ($request['message'] !== null)
                                        <p class="mb-2">
                                            @if ($request['message']['disabled'] === null)
                                                <x-button small :href="$request['message']['href']" modal target="classRequests" testid="messageSteward">{{ $request['message']['words'] }}</x-button>
                                            @else
                                                <x-permitted-action :when="false" :label="$request['message']['words']" testid="messageSteward" :words="$request['message']['disabled']" small />
                                            @endif
                                        </p>
                                    @endif
                                    <x-confirm-action :id="'withdrawClassRequest'.$loop->index" testid="withdrawClassRequest" label="Not interested" :title="'Remove your interest in '.$request['name'].'?'" confirm="Remove"
                                                      method="delete" :action="$request['withdraw']" small :target="\App\Http\Controllers\Portal\Classes\ShowClasses::LISTS"
                                                      :etag="\App\Support\Admin\RecordTags::forForm(request(), WithdrawClassRequest::FORM, $request['etag'])" />
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </x-card>
                <x-card plain title="Suggest a class" id="suggestClassTitle" testid="suggestClass">
                    <x-slot:actions>
                        <x-button variant="soft" :href="$suggest" modal :target="\App\Http\Controllers\Portal\Classes\ShowClasses::LISTS" testid="suggestClassOpen">Suggest a class</x-button>
                    </x-slot:actions>
                </x-card>
                <div id="teachingApplications" class="d-grid gap-3" data-mh-part>
                    @if ($applicationRefused !== null)
                        <div data-testid="applicationRefused"><x-refusal :refusal="$applicationRefused" /></div>
                    @endif
                    @if ($applications !== null)
                        @include('portal.teaching.applications')
                    @endif
                </div>
            </div>
        </x-slot:side>

        <div id="classCourses" data-mh-part>
        @if ($coursesRefused !== null)
            <x-refusal :refusal="$coursesRefused" />
        @elseif ($cards === [])
            <x-empty icon="calendar-event" testid="noCourses">No classes to show</x-empty>
        @else
            <ul class="list-unstyled d-grid gap-3 mb-0" aria-label="{{ ShowClasses::TITLE }}">
                @foreach ($cards as $card)
                    <li>
                        <a class="card card-link text-reset text-decoration-none" href="{{ $card->href }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Portal\Classes\ShowClasses::LISTS }}" data-testid="course">
                            <span class="card-body d-flex flex-wrap justify-content-between align-items-start gap-3">
                                <span class="d-flex flex-column align-items-start gap-1">
                                    <span class="{{ \App\Enums\CalendarTone::Teaching->classes() }}">{{ $card->mark }}</span>
                                    <span class="fw-bold" data-testid="courseName">{{ $card->name }}</span>
                                    @if ($card->who !== [])
                                        <span class="d-flex flex-wrap gap-1">
                                            @foreach ($card->who as $who)
                                                <span class="{{ \App\Enums\CalendarTone::Plain->classes() }}">{{ $who }}</span>
                                            @endforeach
                                        </span>
                                    @endif
                                </span>
                                <span class="d-flex flex-column align-items-end gap-2">
                                    <span class="{{ $card->dot->classes() }}" data-testid="courseLine">{{ $card->line }}</span>
                                    <span @class(['btn', 'btn-sm', 'btn-primary' => $card->actionLeads, 'btn-outline-secondary' => ! $card->actionLeads])>{{ $card->action }}</span>
                                </span>
                            </span>
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
        </div>
    </x-split>

    @if (! $teacher)
        <h2 class="h3 mt-4 mb-3" id="teachingHeading" data-testid="teachingHeading">Teaching</h2>
        <div class="d-grid gap-3 mb-3">
            @if ($about !== [])
                <section class="card mh-card mh-card--plain" aria-label="About teaching" data-testid="aboutTeaching">
                    <div class="card-body">
                        <p class="mb-0">@foreach ($about as $line){{ $line }}@if (! $loop->last)<br>@endif @endforeach</p>
                    </div>
                </section>
            @endif
            @include('portal.classes.teachingBoard')
            <div id="teachingNeeded" data-mh-part>
                @if ($needed !== null)
                    @include('portal.teaching.coursesNeedTeachers')
                @endif
            </div>
        </div>
    @else
        <div id="teachingNeeded" class="mt-3" data-mh-part>
            @if ($needed !== null)
                @include('portal.teaching.coursesNeedTeachers')
            @endif
        </div>
    @endif
</x-layouts.portal>
