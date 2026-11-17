{{--
    The member's home as the approved sketch shows it on a phone (kit/sketch.blade.php), drawn as the
    member's home view draws it: the greeting, then, under 62rem, the badge tile, what is left to finish,
    the calendar and the other cards. The membership card stands in the markup and is shown from 62rem
    alone, beside the calendar with what is left to finish, as the home is today. The tile leads to the
    badge page of the kit; the other links lead back here.
--}}
<div class="mh-page-header">
    <div class="mh-page-header__text">
        <h1 class="page-title" data-testid="greeting">Hello, Sample Person</h1>
    </div>
</div>
<x-calendar :events="$events" :today="$today" id="sketchHomeCalendar" testid="sketchHomeCalendar" views>
    <x-slot:first>
        <x-badge-tile :href="$badgePage" />
        <section class="card mh-card mh-wide-only" aria-labelledby="sketchStandingTitle" data-testid="sketchStanding">
            <div class="card-header"><h2 class="card-title" id="sketchStandingTitle">Your membership</h2></div>
            <div class="card-body">
                <p>Your membership is in good standing.</p>
                <p class="text-secondary mb-0">Plan: Sample plan</p>
                <a class="btn btn-outline-primary mt-3" href="{{ $here }}">Manage membership</a>
            </div>
        </section>
        <x-card title="To finish" id="sketchToFinishTitle" testid="sketchToFinish" flush>
            <ul class="list-group list-group-flush">
                <li class="list-group-item">
                    <p class="mb-2">You have not signed the current version of the sample agreement.</p>
                    <a class="btn btn-sm btn-outline-primary" href="{{ $here }}">Sign now</a>
                </li>
            </ul>
        </x-card>
    </x-slot:first>
    <x-card title="What you owe" id="sketchBalanceTitle" testid="sketchBalance" :href="$here" more="Payments">
        <p class="mb-0">You owe $35.00.</p>
    </x-card>
</x-calendar>
