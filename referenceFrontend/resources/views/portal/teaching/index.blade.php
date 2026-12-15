{{--
    The Teaching page (App\Http\Controllers\Portal\Teaching\ShowTeaching, POR-12, EVT-18, EVT-41, INS-7), in
    two columns (<x-split>), the side on top on a narrow screen.

    For an instructor ($teacher), the main column, in the order they work: "Sessions you teach" ($sessions,
    App\Support\Portal\TaughtSessionLine), each one link to its card, with when and where and how many are
    registered and checked in, today's first, and the mark of a request to move or cancel it that waits. A
    session closed to its instructors with its attendance not submitted ($line->closed) is drawn with the line
    that says so, and its roster drawn disabled, never followed. With none, "No sessions to teach". A refusal of
    the list ($sessionsRefused) is shown in its place. The practice session ($practice, its line,
    docs/design.md EVT-48, POR-21), where the server lists it, is the first row, in the primary color, and the
    only one where the person teaches nothing, so the empty state is then not drawn;
    public/assets/portal/practice.js moves it to the foot of the list and dims it once the person did it, as
    their app data says (data-mh-practice-taken) or the browser's own note does. Under it the instructor's card
    (portal.teaching.board), "Classes you teach" with the person's open offers under their classes.

    For everyone else, the main column holds a plain card: the organization's About teaching ($about, a
    document's text drawn by <x-feature::documents.version-body>), not drawn while it is null, and under it the
    one button Interested in teaching a class ($apply). The instructor's card is drawn empty, so every press
    finds it.

    The side, for everyone: "Your applications" ($applications, portal.teaching.applications) where it is not
    null, with a refusal of its Withdraw ($applicationRefused) over it.

    The head: for an instructor, Your pay ($pay, INS-7), a link to a page of its own; Schedule a session
    ($schedule), which opens its form in a modal, for a person who may schedule one, whose save goes on to the
    new session's card, a page of its own (data-mh-page); and Interested in teaching a class ($apply), which
    opens its form in the modal, for every person whose own record can be read. The page loads
    public/assets/formFits.js, which shows that form's dates only while a class the person offers to teach is
    chosen, and the documents' editor where the person teaches a class, for Edit the class.

    Every press and form of teaching acts in place (public/assets/parts.js) and redraws the parts
    ShowTeaching::BOARD: #teachingBoard, the instructor's card with a refusal of Withdraw or of Pause my teaching
    or Resume my teaching ($pressRefused) over it; and #teachingApplications, "Your applications" with a refusal
    of its Withdraw over it. Each is drawn, if empty, wherever the page is drawn, so that every press finds both.
--}}
@inject('toursTaken', 'App\Services\Tours\ToursTaken')
@use('App\Http\Controllers\Portal\Teaching\ShowApplyToTeach')
@use('App\Http\Controllers\Portal\Teaching\ShowScheduleSession')
@use('App\Http\Controllers\Portal\Teaching\ShowTeaching')
<x-layouts.portal :title="ShowTeaching::TITLE">
    <x-slot:scripts>
        @if ($practice !== null)
            <script src="/assets/portal/practice.js?v={{ (int) filemtime(public_path('assets/portal/practice.js')) }}" defer></script>
        @endif
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        @if (is_array($taught ?? null) && $taught !== [])
            @include('admin.documents.editorAssets')
        @endif
    </x-slot:scripts>
    <x-page-header :title="ShowTeaching::TITLE">
        @if ($teacher)
            <x-slot:actions>
                @if ($pay !== null)
                    <x-button :href="$pay" testid="yourPay">Your pay</x-button>
                @endif
                @if ($schedule !== null)
                    <x-button variant="primary" :href="$schedule" modal testid="scheduleSession" data-mh-page>{{ ShowScheduleSession::TITLE }}</x-button>
                @endif
                @if ($apply !== null)
                    <x-button :variant="$schedule === null ? 'primary' : 'secondary'" :href="$apply" modal :target="\App\Http\Controllers\Portal\Teaching\ShowTeaching::BOARD" testid="interestedInTeaching">{{ ShowApplyToTeach::TITLE }}</x-button>
                @endif
            </x-slot:actions>
        @endif
    </x-page-header>

    <x-split>
        <x-slot:side>
            <div id="teachingApplications" class="d-grid gap-3" data-mh-part>
                @if ($applicationRefused !== null)
                    <div data-testid="applicationRefused"><x-refusal :refusal="$applicationRefused" /></div>
                @endif
                @if ($applications !== null)
                    @include('portal.teaching.applications')
                @endif
            </div>
        </x-slot:side>

        <div class="d-grid gap-3">
            @if ($teacher)
                <x-card title="Sessions you teach" id="teachingTitle" testid="teachingSessions" level="2" flush>
                    @if ($sessionsRefused !== null)
                        <div class="card-body"><x-refusal :refusal="$sessionsRefused" /></div>
                    @elseif ($sessions === [] && $practice === null)
                        <div class="card-body"><x-empty icon="calendar-event" testid="nothingToTeach">No sessions to teach</x-empty></div>
                    @else
                        <div class="list-group list-group-flush" data-mh-practice-list>
                            @if ($practice !== null)
                                <a class="list-group-item list-group-item-action" href="{{ $practice->href }}" data-testid="practiceSession" data-mh-practice data-mh-practice-taken="{{ ($practiceTaken = $toursTaken->practiceDone()) === null ? 'unknown' : ($practiceTaken ? 'true' : 'false') }}">
                                    <span class="d-block fw-bold text-primary">{{ $practice->title }}</span>
                                    <span class="badge bg-primary text-primary-fg">Practice</span>
                                    <span class="d-block text-secondary">Made-up people.</span>
                                </a>
                            @endif
                            @foreach ($sessions as $line)
                                @if ($line->closed !== null)
                                    <div class="list-group-item" data-testid="teachingSessionClosed">
                                        <span class="d-block fw-bold">{{ $line->title }}</span>
                                        <span class="d-block text-secondary">{{ $line->whenAndWhere() }}</span>
                                        <span class="d-block mb-2" data-testid="teachingClosed">{{ $line->closed }}</span>
                                        <span class="btn btn-sm disabled" role="link" aria-disabled="true" data-testid="teachingRosterDisabled">Roster<span class="visually-hidden">, closed</span></span>
                                    </div>
                                @else
                                    <a class="list-group-item list-group-item-action" href="{{ $line->href }}" data-testid="teachingSession">
                                        <span class="d-block fw-bold">{{ $line->title }}</span>
                                        @if ($line->requested !== null)
                                            <x-status tone="warning" data-testid="changeRequested">{{ $line->requested }}</x-status>
                                        @endif
                                        <span class="d-block text-secondary">{{ $line->whenAndWhere() }}</span>
                                        @if ($line->counts !== null)
                                            <span class="d-block" data-testid="teachingCounts">{{ $line->counts }}</span>
                                        @endif
                                    </a>
                                @endif
                            @endforeach
                        </div>
                    @endif
                </x-card>
                @include('portal.teaching.board')
            @else
                <section class="card mh-card mh-card--plain" aria-label="About teaching" data-testid="teachingIntro">
                    <div class="card-body">
                        @if ($about !== null)
                            <div data-testid="aboutTeaching"><x-feature::documents.version-body :body="$about" /></div>
                        @endif
                        @if ($apply !== null)
                            <div @class(['mt-3' => $about !== null])>
                                <x-button variant="primary" :href="$apply" modal :target="\App\Http\Controllers\Portal\Teaching\ShowTeaching::BOARD" testid="interestedInTeaching">{{ ShowApplyToTeach::TITLE }}</x-button>
                            </div>
                        @endif
                    </div>
                </section>
                @include('portal.teaching.board')
            @endif
        </div>
    </x-split>
</x-layouts.portal>
