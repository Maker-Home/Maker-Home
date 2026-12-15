{{--
    The instructor's card on the Teaching page (App\Http\Controllers\Portal\Teaching\ShowTeaching, POR-12),
    one part, #teachingBoard, of the set ShowTeaching::BOARD: a refusal of Withdraw or of Pause my teaching or
    Resume my teaching ($pressRefused) over "Classes you teach" ($taught, portal.teaching.programsYouTeach),
    drawn only where it is not null. It is drawn, if empty, for a person who teaches nothing, so that every
    press of teaching finds it.
--}}
<div id="teachingBoard" class="d-grid gap-3" data-mh-part>
    @if ($pressRefused !== null)
        <div data-testid="pressRefused"><x-refusal :refusal="$pressRefused" /></div>
    @endif
    @if ($taught !== null)
        @include('portal.teaching.programsYouTeach')
    @endif
</div>
