{{--
    The Instructor pay card of a program's page and of a class's page (INS-3), as $pay says
    (App\Http\Controllers\Admin\InstructorPay\InstructorPayCard): the arrangement in one line, "From the
    program." on a class that follows its program, and for a class taught by more than one each instructor
    with their percent, and "Equal parts" where they are. It draws no press. A program's page draws it inside
    its part #instructorPay. A class's page draws it, `bare`, as the words of its section Instructor pay,
    where the class's pay can no longer be set: its attendance is submitted with one set, or it is canceled.
--}}
@if ($bare ?? false)
<div data-testid="instructorPay">
@else
<section class="card mt-3" aria-labelledby="instructorPayTitle" data-testid="instructorPay">
    <div class="card-header">
        <h2 class="card-title" id="instructorPayTitle">Instructor pay</h2>
    </div>
    <div class="card-body">
@endif
        <p class="mb-0" data-testid="payLine">{{ $pay['line'] }}</p>
        @if ($pay['fromProgram'])
            <p class="text-secondary mb-0" data-testid="payFromProgram">From the program.</p>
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
@if ($bare ?? false)
</div>
@else
    </div>
</section>
@endif
