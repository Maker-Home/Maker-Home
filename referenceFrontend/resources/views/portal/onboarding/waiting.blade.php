{{--
    A list of people waiting on the first page of onboarding (portal.onboarding.index): a card titled
    $heading, with $list's rows (portal.onboarding.row), the newest joined first, and More, a link that adds
    the next page and redraws Waiting; for none, $list['empty']; the server's refusal in its words; or, where
    $list is a sentence, why it is not drawn for this person. $cardId is the card's heading's id.
--}}
<x-card :title="$heading" :id="$cardId" testid="onboardingWaitingCard" flush>
    @if (is_string($list))
        <div class="card-body"><p class="text-secondary mb-0" data-testid="waitingWithheld">{{ $list }}</p></div>
    @else
        @if ($list['rows'] !== [])
            <ul class="list-group list-group-flush">
                @foreach ($list['rows'] as $row)
                    @include('portal.onboarding.row', ['row' => $row])
                @endforeach
            </ul>
        @elseif ($list['refusal'] === null)
            <x-empty icon="user" testid="nobodyWaiting">{{ $list['empty'] }}</x-empty>
        @endif
        @if ($list['refusal'] !== null)
            <div class="card-body"><x-refusal :refusal="$list['refusal']" /></div>
        @endif
        @if ($list['more'] !== null)
            <div class="card-footer">
                <a class="btn mh-btn--soft w-100" href="{{ $list['more'] }}" data-mh-target="{{ \App\Http\Controllers\Portal\Onboarding\ShowOnboarding::WAITING }}" data-testid="waitingMore">More</a>
            </div>
        @endif
    @endif
</x-card>
