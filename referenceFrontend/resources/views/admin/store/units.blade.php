{{--
    The units board (App\Http\Controllers\Admin\Store\ShowUnitsBoard, SVC-14): under the page's head, the
    board's bar (<x-list-bar>, $bar: Item, State and Location, Apply and Clear all,
    App\Http\Controllers\Admin\Store\UnitsBoardList), which redraws the board in place; then a card for each item
    with numbered units ($cards), titled with its name, a link to its page. Its first line is how many of its
    units stand in each state, each in its state's tone, and how many people wait. Under it its units as compact
    tiles, in the list's order: where the unit is, its number in its state's tone, its holder's name where the
    API gives it or else its state's words, faded where it is out of use, each a link to the unit's page with the
    board's address ($from) as its way back. A card with no unit under the bar's filters says so; one with more
    units than the board draws says how many more and links to its item's page; one whose units the API refused
    says so in the API's words.
--}}
@use('App\ApiClient\UnitState')
@use('App\Http\Controllers\Admin\Store\ShowUnitsBoard')
@use('App\Support\Admin\ItemWords')
<x-layouts.admin :title="ShowUnitsBoard::TITLE">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header :title="ShowUnitsBoard::TITLE">Where each unit of every item stands today, and who holds it.</x-page-header>

    <x-list-bar :bar="$bar" label="Units" class="mb-3" />

    <x-list-bar.results>
        <div class="d-flex flex-column gap-3" data-testid="unitsBoard">
            @if ($cards === [])
                <x-empty icon="inbox" testid="noItems">No item hands out numbered units.</x-empty>
            @endif
            @foreach ($cards as $card)
                @php($item = $card['item'])
                <x-card :title="$item->name" :id="'units-'.$item->id" :href="route('admin.store.show', ['itemId' => $item->id])" more="Open the item" testid="unitsCard">
                    @if ($item->unitsByState !== null)
                        <div class="d-flex flex-wrap gap-2 mb-3" data-testid="unitsCounts">
                            @foreach (UnitState::cases() as $state)
                                @php($counted = ShowUnitsBoard::count($item->unitsByState, $state))
                                <x-status :tone="ItemWords::unitStateTone($state)" data-testid="unitsCount">{{ $counted }} {{ strtolower(ItemWords::unitState($state)) }}</x-status>
                            @endforeach
                            @if ($item->waitlistLength !== null)
                                <x-status tone="neutral" data-testid="unitsWaiting">{{ $item->waitlistLength }} waiting</x-status>
                            @endif
                        </div>
                    @endif
                    @if ($card['refusal'] !== null)
                        <x-refusal :refusal="$card['refusal']" />
                    @elseif ($card['units'] === [])
                        <x-empty testid="noUnits">{{ \App\Support\Admin\Lists\ListFilter::retiredAlone($kept) ? 'This item has no deleted units.' : ($filtered ? 'No unit of this item is in this view.' : 'This item has no units yet.') }}</x-empty>
                    @else
                        <x-tiles compact :label="'Units of '.$item->name" data-testid="unitTiles">
                            @foreach ($card['units'] as $unit)
                                <x-tile :label="$unit->location" :figure="$unit->number" :note="ShowUnitsBoard::note($unit)" :tone="ItemWords::unitStateTone($unit)" :muted="ShowUnitsBoard::muted($unit)"
                                        :href="route('admin.store.unit', ['itemUnitId' => $unit->id, ...$from])" testid="unitTile" data-state="{{ $unit->state instanceof UnitState ? $unit->state->value : $unit->state }}" />
                            @endforeach
                        </x-tiles>
                        @if ($card['more'] > 0)
                            <p class="mt-3 mb-0" data-testid="unitsMore">{{ $card['more'] }} more units are not shown here. <a href="{{ route('admin.store.show', ['itemId' => $item->id]) }}">See them on the item's page</a>.</p>
                        @endif
                    @endif
                </x-card>
            @endforeach
        </div>
    </x-list-bar.results>
</x-layouts.admin>
