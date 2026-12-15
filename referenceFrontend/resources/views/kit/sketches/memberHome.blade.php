{{--
    The member's home as the approved sketch shows it on a phone (kit/sketch.blade.php), drawn as the
    member's home view draws it: at the top the standing's warning (portal.home.standing), here a canceled
    membership with Keep membership; under 62rem, the badge tile, what is left to finish, the calendar and
    the other cards. The home has no membership card. The tile leads to the badge page of the kit; the
    other links lead back here.
--}}
<x-page-header title="Home" visually-hidden data-testid="pageTitle" />
<x-alert tone="warning" data-testid="sketchStanding">
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
        <p class="mb-0">Your membership is canceled. It ends on 28 December 2026.</p>
        <x-button variant="primary" small :href="$here">Keep membership</x-button>
    </div>
</x-alert>
<x-calendar :sessions="$sessions" :today="$today" id="sketchHomeCalendar" testid="sketchHomeCalendar" views>
    <x-slot:first>
        <x-feature::badge.badge-tile :href="$badgePage" />
        <x-card title="To finish" id="sketchToFinishTitle" testid="sketchToFinish" flush>
            <ul class="list-group list-group-flush">
                <li class="list-group-item">
                    <p class="mb-2">You have not signed the current version of the sample agreement.</p>
                    <x-button small :href="$here">Sign now</x-button>
                </li>
            </ul>
        </x-card>
    </x-slot:first>
    <x-card title="What you owe" id="sketchBalanceTitle" testid="sketchBalance" :href="$here" more="Payments">
        <p class="mb-0">You owe $35.00.</p>
    </x-card>
</x-calendar>
