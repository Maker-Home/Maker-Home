{{--
    The instructor's two cards on the page of classes (App\Http\Controllers\Portal\Classes\ShowClasses,
    POR-12), one part, #teachingBoard, of the set ShowClasses::BOARD: a refusal of Withdraw or of Mark
    active ($pressRefused) over "Classes that need a teacher" ($needs, portal.teaching.needTeacher) and
    "Courses you teach" ($taught, portal.teaching.coursesYouTeach), each drawn only where it is not null.
    It is drawn, if empty, for a person who teaches nothing, so that every press of teaching finds it.
--}}
<div id="teachingBoard" class="d-grid gap-3" data-mh-part>
    @if ($pressRefused !== null)
        <div data-testid="pressRefused"><x-refusal :refusal="$pressRefused" /></div>
    @endif
    @if ($needs !== null)
        @include('portal.teaching.needTeacher')
    @endif
    @if ($taught !== null)
        @include('portal.teaching.coursesYouTeach')
    @endif
</div>
