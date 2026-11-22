{{--
    The classes the person teaches (App\Http\Controllers\Portal\Teaching\ShowTeaching, POR-12): each
    ($classes, App\Support\Portal\TaughtClass) one link to its roster, with when and where and how many
    are registered and checked in, today's first, and the mark of a request to move or cancel it that waits. A
    class closed to its instructors with its attendance not submitted ($class->closed) is drawn with the
    line that says so, and its roster drawn disabled, never followed. With none, "No classes to teach". A refusal of the list
    ($refused) is shown in its place. The sentence of attendance just submitted is drawn at the top.
    Schedule a class opens its form ($schedule) in a modal, drawn only for a person who may schedule one;
    its save goes on to the new class's roster, a page of its own (data-mh-page). Your pay ($pay, INS-7)
    is a link in the head to a page of its own, drawn for a teacher.

    The practice class ($practice, its card's address, POR-21) is the first row, in the primary color, and
    the only one where the person teaches nothing, so the empty state is then not drawn. It is not drawn
    where the list was refused or Teaching is not offered. public/assets/portal/practice.js moves it to the
    foot of the list and dims it once the browser keeps that it was done, which it writes where the page
    says practice attendance was just submitted ($practiceDone, marked data-mh-practice-done).

    Under Classes, the instructor's cards (App\Services\Portal\TeachingBoard): "Classes that need a
    teacher" ($needs, portal.teaching.needTeacher) and "Courses you teach" ($taught,
    portal.teaching.coursesYouTeach), each drawn only where it is not null. A refusal of Withdraw or of
    Mark active ($pressRefused) is drawn over them, in the server's words.

    The Classes card and the instructor's cards are drawn for a teacher alone ($teacher). For a person who
    is not, the organization's words about teaching ($about, its lines) stand first, in a plain card with no
    title, as plain text with each line break kept, and are not drawn while there are none. Every person is
    then shown "Courses that need teachers" ($needed, portal.teaching.coursesNeedTeachers) and, where it is
    not null, "Your applications" ($applications, portal.teaching.applications), whose Withdraw is refused
    there as well.

    Those cards are one part (#teachingBoard, App\Http\Controllers\Portal\Teaching\ShowTeaching::BOARD),
    which each of their presses and forms names: Withdraw (behind the kit's "are you sure"), Mark active
    and Mark not active, Offer to teach, and Interested in teaching a course in the page's head, each opening
    its form in the modal. Each
    acts in place (public/assets/parts.js): the cards are drawn again, with the refusal over them, and a
    notice says what was done. Each class is a link to a page of its own.
--}}
@inject('toursTaken', 'App\Services\Tours\ToursTaken')
@use('App\Http\Controllers\Portal\Teaching\ShowTeaching')
@use('App\Services\Portal\PracticeClass')
<x-layouts.portal :title="ShowTeaching::TITLE">
    @if ($practice !== null)
        <x-slot:scripts>
            <script src="/assets/portal/practice.js?v={{ (int) filemtime(public_path('assets/portal/practice.js')) }}" defer></script>
        </x-slot:scripts>
    @endif
    <x-page-header :title="ShowTeaching::TITLE">
        <x-slot:actions>
            @if ($pay !== null)
                <a class="btn btn-outline-primary" href="{{ $pay }}" data-testid="yourPay">Your pay</a>
            @endif
            @if ($schedule !== null)
                <a class="btn btn-primary" href="{{ $schedule }}" data-mh-modal data-mh-page data-testid="scheduleClass">Schedule a class</a>
            @endif
            @if ($needed !== null)
                <a class="btn {{ $schedule === null ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ route('portal.teaching.applications.new') }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Portal\Teaching\ShowTeaching::BOARD }}" data-testid="interestedInTeaching">{{ \App\Http\Controllers\Portal\Teaching\ShowApplyToTeach::TITLE }}</a>
            @endif
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.done')
    @if ($practiceDone !== null)
        <div class="alert alert-success" role="status" data-testid="practiceDone" data-mh-practice-done>{{ $practiceDone }}</div>
    @endif

    @if (! $teacher && $about !== [])
        <section class="card mh-card mh-card--plain" aria-label="About teaching" data-testid="aboutTeaching">
            <div class="card-body">
                <p class="mb-0">@foreach ($about as $line){{ $line }}@if (! $loop->last)<br>@endif @endforeach</p>
            </div>
        </section>
    @endif
    @if ($teacher)
        <x-card title="Classes" id="teachingTitle" testid="teachingClasses" flush>
            @if ($refused !== null)
                <div class="card-body"><x-refusal :refusal="$refused" /></div>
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
                                    <span class="badge bg-warning-lt" data-testid="changeRequested">{{ $class->requested }}</span>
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
    @endif
    <div id="teachingBoard" data-mh-part>
        @if ($pressRefused !== null)
            <div class="mb-3" data-testid="pressRefused"><x-refusal :refusal="$pressRefused" /></div>
        @endif
        @if ($needs !== null)
            @include('portal.teaching.needTeacher')
        @endif
        @if ($taught !== null)
            @include('portal.teaching.coursesYouTeach')
        @endif
        @if ($needed !== null)
            @include('portal.teaching.coursesNeedTeachers')
        @endif
        @if ($applications !== null)
            @include('portal.teaching.applications')
        @endif
    </div>
</x-layouts.portal>
