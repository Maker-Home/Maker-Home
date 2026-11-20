{{--
    The people found by the name on the first page of onboarding (portal.onboarding.index): a card titled
    $heading, with $found's rows (portal.onboarding.row), "Nobody found." for none, and the server's
    refusal in its words. $cardId is the card's heading's id and $testid the card's.
--}}
<x-card :title="$heading" :id="$cardId" :testid="$testid" flush>
    @if ($found['refusal'] !== null)
        <div class="card-body"><x-refusal :refusal="$found['refusal']" /></div>
    @endif
    @if ($found['rows'] === [] && $found['refusal'] === null)
        <x-empty icon="user" testid="nobodyFound">Nobody found.</x-empty>
    @elseif ($found['rows'] !== [])
        <ul class="list-group list-group-flush">
            @foreach ($found['rows'] as $row)
                @include('portal.onboarding.row', ['row' => $row])
            @endforeach
        </ul>
    @endif
</x-card>
