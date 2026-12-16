{{--
    The page a visitor joins a mailing list from (App\Http\Controllers\Public\Lists\ShowListJoin): the card
    alone (public/lists/joinCard), so the organization's website can link to it. Where no list is open to
    the public it says so in one sentence, and where the lists cannot be read it says why ($unreadable).
--}}
@use('App\Http\Controllers\Public\Lists\ShowListJoin')
<x-layouts.public :title="ShowListJoin::TITLE" width="reading" :canonical="route('lists.join')" description="Sign up for the mailing lists to hear about classes and events.">
    <x-page-header :title="ShowListJoin::TITLE" />
    @if ($card !== null)
        @include('public.lists.joinCard', ['card' => $card, 'plain' => false])
    @else
        <p data-testid="listJoinNone">{{ $unreadable ?? ShowListJoin::NONE }}</p>
    @endif
</x-layouts.public>
