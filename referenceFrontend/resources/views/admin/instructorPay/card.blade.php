{{--
    The Instructor pay card of a course's page and of a class's page (INS-3), as $pay says
    (App\Http\Controllers\Admin\InstructorPay\InstructorPayCard): the arrangement in one line, "From the
    course." on a class that follows its course, and for a class taught by more than one each instructor
    with their percent, and "Equal parts" where they are. It draws no press: the arrangement is set in the
    course's or the class's Edit. Each page that draws the card draws it inside its part #instructorPay.
--}}
<section class="card mt-3" aria-labelledby="instructorPayTitle" data-testid="instructorPay">
    <div class="card-header">
        <h2 class="card-title" id="instructorPayTitle">Instructor pay</h2>
    </div>
    <div class="card-body">
        <p class="mb-0" data-testid="payLine">{{ $pay['line'] }}</p>
        @if ($pay['fromCourse'])
            <p class="text-secondary mb-0" data-testid="payFromCourse">From the course.</p>
        @endif
        @if ($pay['shares'] !== [])
            <ul class="mb-0 mt-2" data-testid="payShares">
                @foreach ($pay['shares'] as $share)
                    <li>{{ $share->name }}: {{ $share->percent }}%</li>
                @endforeach
            </ul>
            @if ($pay['sharesEqual'])
                <p class="text-secondary mb-0" data-testid="payEqual">Equal parts</p>
            @endif
        @endif
    </div>
</section>
