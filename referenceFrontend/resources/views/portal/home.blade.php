{{--
    The member's home (App\Http\Controllers\Portal\Home\ShowHome): the person's name, then the calendar at
    the centre with the cards beside it on a wide screen. On a phone the membership and what is left to
    finish stand above the calendar, and the rest below it. Each card shows what one operation answered,
    or the API's refusal in its own words; a card with nothing to tell says so in a plain sentence, or is
    not drawn where the plan says it is not.

    The calendar is what the server lists for the person ($calendar, App\Support\Calendar\CalendarShown),
    with its three views.

    The membership card carries the name and the sentence for the portal's own script, which keeps them on
    the phone for the offline page, with the moment they were read (POR-3); it carries them only when both
    were read. $paidThrough is the last day paid for, in words. $emailToConfirm is the address for messages
    while it is not confirmed; $secondFactorMissing whether the person holds a role with no second factor;
    $agreementsDue the agreements they are not current in. $balance is null where there is nothing owed,
    overdue or in credit. $waiting is null for a person with no role, or the fullest queues given to them.
--}}
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MoneyAmount')
@use('App\Support\Admin\Words')
@use('App\Http\Controllers\Portal\Home\ShowHome')
@inject('slots', 'App\Support\Portal\PortalSlots')
@php
    $emailLinkRefused = $faults->refusalFor(ShowHome::EMAIL_LINK_FORM);
    $toFinish = $emailToConfirm !== null || $emailLinkRefused !== null || $secondFactorMissing || $agreementsDue !== [] || $agreementsRefused !== null;
@endphp
<x-layouts.portal title="Home">
    <div class="mh-page-header">
        <div class="mh-page-header__text">
            <h1 class="page-title" data-testid="greeting">{{ $person !== null ? 'Hello, '.$person->name : 'Your portal' }}</h1>
        </div>
    </div>
    @include('admin.shared.done')

    <x-calendar :feed="$calendar" id="calendar" title="Coming up" testid="calendar" views>
        <x-slot:first>
            @if ($recordRefused !== null)
                <x-refusal :refusal="$recordRefused" />
            @else
                <section class="card mh-card" aria-labelledby="standingTitle" data-testid="standing"
                         @if ($standing !== null) data-mh-keep data-name="{{ $person?->name }}" data-standing="{{ $standing }}" @endif>
                    <div class="card-header"><h2 class="card-title" id="standingTitle">Your membership</h2></div>
                    <div class="card-body">
                        @if ($membershipsRefused !== null)
                            <x-refusal :refusal="$membershipsRefused" />
                        @else
                            <p @class(['mb-0' => $told === null]) data-testid="standingWords">{{ $standing }}</p>
                            @if ($told !== null)
                                <p @class(['text-secondary', 'mb-0' => $paidThrough === null, 'mb-1' => $paidThrough !== null])>Plan: {{ $told->plan->name }}</p>
                                @if ($paidThrough !== null)
                                    <p class="mb-0 text-secondary" data-testid="paidThrough">Paid through {{ $paidThrough }}</p>
                                @endif
                            @endif
                        @endif
                    </div>
                </section>
            @endif

            @if ($toFinish)
                <x-card title="To finish" id="toFinishTitle" testid="toFinish" flush>
                    <ul class="list-group list-group-flush">
                        @if ($emailToConfirm !== null || $emailLinkRefused !== null)
                            <li class="list-group-item" data-testid="confirmEmail">
                                @if ($emailLinkRefused !== null)
                                    <x-refusal :refusal="$emailLinkRefused" />
                                @endif
                                @if ($emailToConfirm !== null)
                                    <p class="mb-2">Confirm your address for messages, {{ $emailToConfirm }}, with the link sent to it. Until then, messages to it leave out what you typed.</p>
                                    <form method="post" action="{{ route('portal.home.emailLink') }}">
                                        @csrf
                                        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $emailLinkKey }}">
                                        <button type="submit" class="btn btn-sm btn-outline-primary">Send the link again</button>
                                    </form>
                                @endif
                            </li>
                        @endif
                        @if ($secondFactorMissing)
                            <li class="list-group-item" data-testid="setUpSecondFactor">
                                <p class="mb-2">You hold a role, and a role works only once you sign in with a second factor.</p>
                                <a class="btn btn-sm btn-outline-primary" href="{{ route('portal.secondFactors') }}">Set up a second factor</a>
                            </li>
                        @endif
                        @if ($agreementsRefused !== null)
                            <li class="list-group-item" data-testid="agreementsRefused">
                                <x-refusal :refusal="$agreementsRefused" />
                            </li>
                        @endif
                        @foreach ($agreementsDue as $agreement)
                            <li class="list-group-item" data-testid="agreementDue">
                                <p class="mb-0">You have not signed the current version of {{ $agreement->name }}.</p>
                            </li>
                        @endforeach
                    </ul>
                </x-card>
            @endif
        </x-slot:first>

        @if ($balance !== null || $balanceRefused !== null)
            <x-card title="What you owe" id="balanceTitle" testid="balance">
                @if ($balanceRefused !== null)
                    <x-refusal :refusal="$balanceRefused" />
                @else
                    <dl class="row mb-0">
                        <dt class="col-7">You owe</dt>
                        <dd class="col-5 text-end" data-testid="owed">{{ MoneyAmount::shown($balance->owed->amount, $balance->owed->currency) }}</dd>
                        <dt class="col-7">Of that, overdue</dt>
                        <dd class="col-5 text-end" data-testid="overdue">{{ MoneyAmount::shown($balance->overdue->amount, $balance->overdue->currency) }}</dd>
                        <dt class="col-7">In credit</dt>
                        <dd class="col-5 text-end mb-0" data-testid="inCredit">{{ MoneyAmount::shown($balance->inCredit->amount, $balance->inCredit->currency) }}</dd>
                    </dl>
                @endif
            </x-card>
        @endif

        @if ($children !== [])
            <x-card title="Your children" id="childrenTitle" testid="children" flush>
                <div class="list-group list-group-flush">
                    @foreach ($children as $child)
                        <a class="list-group-item list-group-item-action" href="{{ route('portal.profile.child', ['personId' => $child->id]) }}">{{ $child->name }}<span class="visually-hidden">: their contact details</span></a>
                    @endforeach
                </div>
            </x-card>
        @endif

        @if ($waiting !== null)
            <x-card title="Waiting for you" id="waitingTitle" testid="waitingForYou" :href="route('admin.home')" more="Admin home">
                @if ($waitingRefused !== null)
                    <x-refusal :refusal="$waitingRefused" />
                @elseif ($waiting === [])
                    <x-empty testid="nothingWaiting">Nothing is waiting.</x-empty>
                @else
                    <x-tiles label="The fullest of your queues">
                        @foreach ($waiting as $queue)
                            @php $key = $queue->key instanceof \BackedEnum ? (string) $queue->key->value : $queue->key; @endphp
                            <x-tile :href="$queue->key instanceof \App\ApiClient\QueueKey ? route('admin.queues.show', ['queueKey' => $key]) : route('admin.home')"
                                    :label="Words::of($queue->key)" :figure="(string) $queue->count" attention :testid="'waiting-'.$key" />
                        @endforeach
                    </x-tiles>
                @endif
            </x-card>
        @endif

        @foreach ($slots->cards() as $card)
            @include($card)
        @endforeach
    </x-calendar>
</x-layouts.portal>
