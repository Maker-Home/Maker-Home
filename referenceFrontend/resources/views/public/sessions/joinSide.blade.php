{{--
    The side of a session for members that offers joining (App\Http\Controllers\Public\Sessions\JoinSide),
    in the panel of public/sessions/panel.blade.php for a caller outside its audience: "Not a member yet?", one sentence under it, the
    organization's reasons to join where it wrote them, as plain text with each line kept, each plan joined
    online with its price, and "See membership", which leads to the join page. $join is the
    side.
--}}
@use('App\Http\Controllers\Public\Sessions\JoinSide')
<x-feature::sessions.register.side id="eventJoinTitle" :title="JoinSide::TITLE" :line="JoinSide::LINE" level="2" data-testid="eventJoin">
    @if ($join->reasons !== [])
        <p class="mb-3" data-testid="eventJoinReasons">
            @foreach ($join->reasons as $line)
                {{ $line }}@if (! $loop->last)<br>@endif
            @endforeach
        </p>
    @endif
    @if ($join->plans !== [])
        <ul class="list-unstyled mb-3" data-testid="eventJoinPlans">
            @foreach ($join->plans as $plan)
                <li class="d-flex justify-content-between gap-2 mb-2" data-testid="eventJoinPlan">
                    <span>{{ $plan['name'] }}</span>
                    <span class="fw-medium">{{ $plan['price'] }}</span>
                </li>
            @endforeach
        </ul>
    @endif
    <x-button variant="primary" href="/join" testid="eventJoinButton" class="w-100">{{ JoinSide::BUTTON }}</x-button>
</x-feature::sessions.register.side>
